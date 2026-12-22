<?php

declare(strict_types=1);

namespace App\Chat;

use App\Chat\Guard\AnswerGuard;
use App\Chat\Guard\GuardedTurn;
use App\Chat\Guard\GuardRetry;
use App\Context\ConversationPreferences;
use App\Model\ModelChoice;
use App\OpenRouter\OpenRouterBilling;
use App\SystemPrompt\SentSystemPrompt;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * One turn of the agent, the same for the worker, the console and the evals: the agent call, streamed,
 * then the harness's guards (Guard\AnswerGuard) and their retries. The caller keeps what is its own (the turn's row,
 * failures, display) and follows the turn through its TurnObserver.
 */
final readonly class TurnRunner
{
    // Retries of one turn by the guards, all together: each one is a whole agent call.
    public const int MAX_RETRIES = 2;

    public function __construct(
        private MessageStoreInterface $store,
        private LocaleSwitcher $localeSwitcher,
        private ModelRoundLogger $roundLogger,
        private OpenRouterBilling $billing,
        private TurnMetricsRecorder $metrics,
        private ClockInterface $clock,
        private ModelChoice $choice,
        private SentSystemPrompt $sentPrompt,
        private StopSignal $stopSignal,
        #[Target('agent')]
        private LoggerInterface $logger,
        /** @var iterable<string, AnswerGuard> by name, highest priority first */
        #[AutowireIterator(AnswerGuard::TAG, indexAttribute: 'name')]
        private iterable $guards,
    ) {
    }

    /**
     * Runs the turn and records its figures (TurnMetrics), whether it answers or fails: a failure is recorded, then
     * thrown again for the caller to handle.
     */
    public function run(AgentInterface $agent, TurnRequest $request, TurnObserver $observer): TurnResult
    {
        $startedAt = $this->clock->now();
        // hrtime(): a monotonic duration, which neither Clock nor Stopwatch (microtime) measures.
        $start = hrtime(true);
        // The worker chooses nothing beforehand: the turn's model is its connector's. The console and the evals choose
        // first, possibly another OpenRouter model (ModelChoice).
        $chosenHere = null === $this->choice->connector();
        if ($chosenHere) {
            $this->choice->choose($request->connector);
        }
        // Noted by the first model call of this turn, read by the metrics at its end.
        $this->sentPrompt->reset();
        // Read by a tool waiting for the sandbox: a stop interrupts the running command.
        $this->stopSignal->watch(static fn (): bool => null !== $observer->stopKind());
        try {
            try {
                // The user's language for the whole turn: system prompt, injected context, retries. The
                // execution is lazy: it is consumed inside, by stream().
                $result = $this->localeSwitcher->runWithLocale($request->locale, fn (): TurnResult => $this->turn($agent, $request, $observer, $start));
            } catch (\Throwable $e) {
                $this->metrics->record($request, $startedAt, $this->elapsedMs($start), TurnOutcome::ofError($e));

                throw $e;
            }
            $this->metrics->record($request, $startedAt, $result->durationMs, $result->outcome);

            return $result;
        } finally {
            $this->sentPrompt->reset();
            $this->stopSignal->reset();
            if ($chosenHere) {
                $this->choice->reset();
            }
        }
    }

    private function turn(AgentInterface $agent, TurnRequest $request, TurnObserver $observer, int $start): TurnResult
    {
        $id = $request->conversationId;
        $storedBefore = $request->storedBefore;
        $call = fn (UserMessage $message): array => $this->stream($agent, ConversationPreferences::apply(MessageBag::forId($id, $message), $request->locale, $request->timezone), $observer);
        $retries = [];
        // Stopped before it started: nothing is sent, not even the question.
        $this->throwIfStopped($observer);
        [$text, $answer] = $call($request->question);
        $stored = $this->store->load($id);

        // Each guard at most once, in priority order, within a common budget: a retry costs a whole agent call.
        foreach ($this->guards as $name => $guard) {
            if (\count($retries) >= self::MAX_RETRIES) {
                break;
            }
            $refusal = $guard->check(new GuardedTurn($text, $stored, $storedBefore));
            if (!$refusal instanceof GuardRetry) {
                continue;
            }
            $this->logger->warning('Guard {guard} refused the answer: retrying the turn.', ['guard' => $name, 'details' => $refusal->details]);
            $this->throwIfStopped($observer);
            $retries[] = $retry = new TurnRetry($name, $refusal->details);
            $observer->retrying($retry);
            [$text, $answer] = $call($retry->message($refusal->prompt));
            $stored = $this->store->load($id);
        }

        $this->roundLogger->log($stored, $storedBefore);
        if ('' === trim($text)) {
            // The empty answer is in the store: the thread shows it as a note (EmptyAnswer::is()).
            $this->logger->warning('Answer still empty after the guards: giving up on the turn.');
        }

        return $this->result($text, $answer, $retries, \array_slice($stored->getMessages(), $storedBefore), $this->elapsedMs($start));
    }

    /**
     * @throws TurnStopped
     */
    private function throwIfStopped(TurnObserver $observer): void
    {
        $kind = $observer->stopKind();
        if (null !== $kind) {
            throw new TurnStopped($kind);
        }
    }

    private function elapsedMs(int $start): int
    {
        return intdiv(hrtime(true) - $start, 1_000_000);
    }

    /**
     * One agent call (tool loop included), streamed. Returns every text of the call (a blank line between two model
     * calls), and the text of its last model call.
     *
     * A stop request cancels the execution: the HTTP response being read is closed at once, a tool about to run is
     * skipped, a command running in the sandbox is interrupted (RunCommand, through StopSignal). The agent then stores
     * nothing more (the question and the finished tool rounds stay, the text being written is dropped), and
     * TurnStopped is thrown.
     *
     * @return array{string, string}
     *
     * @throws TurnStopped
     */
    private function stream(AgentInterface $agent, MessageBag $bag, TurnObserver $observer): array
    {
        $execution = $agent->call($bag, ['stream' => true]);
        /** @var string $text grows below, read by the closure */
        $text = '';
        // Start of the current model call's text: what came before is saved with its round (thread entries).
        $offset = 0;
        $execution->onProgress(static function (Progress $progress) use ($observer, $execution, &$text, &$offset): void {
            $payload = $progress->getPayload();
            if (Progress::STAGE_MODEL_REQUEST === $progress->getStage()) {
                // A ```scene stuck to the announcement before it ("Voici :```scene") is no block for the guards, which
                // then took its positions for amounts and never checked that it can be drawn.
                if ('' !== $text) {
                    $text .= "\n\n";
                }
                $offset = \strlen($text);
                $observer->beforeModelCall();
            } elseif (Progress::STAGE_TOOL_CALL === $progress->getStage() && $payload instanceof ToolCall) {
                $observer->beforeToolCall($payload);
            }
            // After the stage's own signal: the model request is already sent (cancel() closes it), the tool not run yet.
            if (null !== $observer->stopKind()) {
                $execution->cancel();
            }
        });

        foreach ($execution->asTextStream() as $delta) {
            $text .= $delta;
            $observer->text(substr($text, $offset), false);
        }
        // Checked before the guards: a cancelled stream ends without error, often with an empty text (EmptyAnswer).
        if (ExecutionStatus::Cancelled === $execution->getStatus()) {
            throw new TurnStopped($observer->stopKind() ?? TurnFailure::STOPPED);
        }
        $observer->text(substr($text, $offset), true);

        return [$text, substr($text, $offset)];
    }

    /**
     * @param list<TurnRetry>                                           $retries
     * @param array<int, \Symfony\AI\Platform\Message\MessageInterface> $turn    the messages the turn stored
     */
    private function result(string $text, string $answer, array $retries, array $turn, int $durationMs): TurnResult
    {
        $toolCalls = 0;
        $usage = null;
        foreach ($turn as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }
            $toolCalls += \count($message->getToolCalls());
            $call = Usage::of($message, $this->billing);
            if ($call instanceof Usage) {
                $usage = $usage?->plus($call) ?? $call;
            }
        }

        return new TurnResult($text, $answer, $retries, $toolCalls, $usage, TurnOutcome::ofText($text), $durationMs);
    }
}
