<?php

declare(strict_types=1);

namespace App\Context;

use App\Attachment\ReadableKinds;
use App\Chat\FailedTurn;
use App\Sharing\LimitReached;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compaction: replaces a conversation's old turns with a summary, without touching the stored history.
 *
 * The MessageStore is append-only: messages are never rewritten. The summary lives in the conversation's
 * metadata (persisted with it) as {summary, covered, last_answer}, where "covered" is the number
 * of messages it replaces. At send time, the model receives: system prompt + summary + remaining messages.
 *
 * Guard: "last_answer" is the assistant's last text answer among the summarized messages, copied
 * verbatim. A small model may ignore the instruction and shrink "here are the amounts: …" to "some amounts
 * were found"; the most recent working state survives anyway.
 */
final readonly class ConversationCompactor
{
    public const string METADATA_KEY = 'compaction';
    // Model that handled the conversation: gives its context window from the history alone.
    public const string MODEL_KEY = 'model';
    // Compaction history, to show them in the thread (the current summary itself is under METADATA_KEY).
    public const string HISTORY_KEY = 'compactions';

    // Number of recent user turns always sent as is (a turn = a user message and what follows it).
    private const int KEPT_TURNS = 2;
    private const int MAX_TOOL_RESULT_CHARS = 600;
    // ~600 tokens: enough to keep a list of results without eating into the local model's 16k window.
    private const int MAX_LAST_ANSWER_CHARS = 2000;

    public function __construct(
        private Summarizer $summarizer,
        private TokenEstimator $estimator,
        private ContextWindows $windows,
        #[Autowire(param: 'app.compaction_threshold')]
        private float $threshold,
        #[Target('agent')]
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
        private EventDispatcherInterface $dispatcher,
        private ToolResultEviction $eviction,
        // Null in the unit tests that use no OpenRouter model (as ContextWindows).
        private ?ReadableKinds $readable = null,
        // Null in the unit tests that count the history alone.
        private ?PromptOverhead $overhead = null,
        // Null in the unit tests that estimate at the default ratio.
        private ?TokenCalibration $calibration = null,
    ) {
    }

    public function status(MessageBag $conversation, ?string $model = null): ContextStatus
    {
        $model ??= $conversation->getMetadata()->get(self::MODEL_KEY);
        $model = \is_string($model) ? $model : null;
        $window = $this->windows->of($model);

        $limit = (int) ($window * $this->threshold);
        // Sent with the history at every call: the summary and the last answer, the system prompt, the tool definitions
        // and the injected context (PromptOverhead).
        $extra = ($this->summary($conversation) ?? '').($this->lastAnswer($conversation) ?? '').($this->overhead?->of($conversation, $model) ?? '');
        $readable = $this->readable?->ofCalledModel($model) ?? [];
        // The real tokens of the conversation's last call, plus an estimate of what changed since.
        $id = $conversation->getId();
        $calibration = $this->calibration?->of($id instanceof Uuid ? $id : null, $model) ?? new Calibration();

        return new ContextStatus(
            // What actually goes to the model: old tool results beyond the threshold are evicted from it (ToolResultEviction).
            estimatedTokens: max(0, $this->estimator->estimate($this->eviction->fit($this->pendingMessages($conversation), $limit, $extra, $readable, $calibration), $extra, $readable, $calibration->charsPerToken) + $calibration->correction),
            window: $window,
            limit: $limit,
            coveredMessages: $this->covered($conversation),
            totalMessages: \count($this->messages($conversation)),
        );
    }

    /**
     * Called before each turn: only summarizes if the context exceeds the threshold.
     */
    public function compactIfNeeded(MessageBag $conversation, string $model): bool
    {
        $conversation->getMetadata()->add(self::MODEL_KEY, $model);
        $status = $this->status($conversation, $model);
        if (!$status->overThreshold()) {
            return false;
        }

        $this->logger->info(\sprintf('Context at %d %% (~%d/%d tokens): compacting.', (int) round($status->ratio() * 100), $status->estimatedTokens, $status->window));

        return $this->compact($conversation, $model);
    }

    /**
     * Summarizes everything before the last KEPT_TURNS turns. Incremental: the previous summary is carried over, not recomputed.
     *
     * The summary is written by the conversation's model (by default the one recorded in its metadata).
     */
    public function compact(MessageBag $conversation, ?string $model = null): bool
    {
        $model ??= $conversation->getMetadata()->get(self::MODEL_KEY);
        if (!\is_string($model)) {
            $this->logger->info('Compaction: conversation model unknown, nothing to do.');

            return false;
        }

        $pending = $this->pendingMessages($conversation);
        $cut = $this->cutIndex($pending);
        if ($cut <= 0) {
            $this->logger->info('Compaction: nothing to summarize (too few turns).');

            return false;
        }

        try {
            $summary = $this->summarizer->summarize($model, $this->summaryPrompt($this->summary($conversation), \array_slice($pending, 0, $cut)));
        } catch (\Throwable $e) {
            // A sharing limit stops the turn: the agent's own call would be refused right after anyway.
            if (LimitReached::in($e) instanceof LimitReached) {
                throw $e;
            }
            // Better a context that is too long than a lost turn: carry on without compacting.
            $this->logger->warning('Compaction failed: '.$e->getMessage());

            return false;
        }

        $covered = $this->covered($conversation) + $cut;
        // No text answer in the summarized slice (only tool calls): the previous one remains the most recent.
        $lastAnswer = $this->lastAnswerIn(\array_slice($pending, 0, $cut)) ?? $this->lastAnswer($conversation);
        $conversation->getMetadata()->add(self::METADATA_KEY, array_filter(
            ['summary' => trim($summary), 'covered' => $covered, 'last_answer' => $lastAnswer],
            static fn (string|int|null $value): bool => null !== $value,
        ));
        $this->logger->info(\sprintf('Compaction: %d messages replaced by a %d-character summary.', $cut, mb_strlen($summary)));

        $compaction = new Compaction(\count($this->messages($conversation)), $cut, trim($summary), $lastAnswer);
        $conversation->getMetadata()->add(self::HISTORY_KEY, [
            ...array_map(static fn (Compaction $c): array => $c->toArray(), $this->recordedHistory($conversation)),
            $compaction->toArray(),
        ]);
        $this->dispatcher->dispatch(new ConversationCompacted($conversation->getId(), $compaction));

        return true;
    }

    public function summary(MessageBag $conversation): ?string
    {
        $state = $conversation->getMetadata()->get(self::METADATA_KEY);

        return \is_array($state) && \is_string($state['summary'] ?? null) ? $state['summary'] : null;
    }

    /**
     * The last answer given to the user before the cut, verbatim (see the guard above).
     */
    public function lastAnswer(MessageBag $conversation): ?string
    {
        $state = $conversation->getMetadata()->get(self::METADATA_KEY);

        return \is_array($state) && \is_string($state['last_answer'] ?? null) ? $state['last_answer'] : null;
    }

    /**
     * Every compaction of the conversation, from oldest to most recent.
     *
     * A conversation compacted before the history existed only has its current summary: it is placed at the cut,
     * since there is no knowing when it was made.
     *
     * @return list<Compaction>
     */
    public function history(MessageBag $conversation): array
    {
        $history = $this->recordedHistory($conversation);
        $summary = $this->summary($conversation);
        if ([] === $history && null !== $summary) {
            $covered = $this->covered($conversation);

            return [new Compaction($covered, $covered, $summary, $this->lastAnswer($conversation))];
        }

        return $history;
    }

    /**
     * The messages still sent as is to the model (those the summary does not cover).
     *
     * @return list<MessageInterface>
     */
    public function pendingMessages(MessageBag $conversation): array
    {
        return \array_slice($this->messages($conversation), $this->covered($conversation));
    }

    /**
     * Always cuts just before a user message: a tool call is never separated from its result.
     *
     * @param list<MessageInterface> $messages
     */
    private function cutIndex(array $messages): int
    {
        $userIndexes = array_keys(array_filter($messages, static fn (MessageInterface $m): bool => $m instanceof UserMessage));

        return \count($userIndexes) > self::KEPT_TURNS ? $userIndexes[\count($userIndexes) - self::KEPT_TURNS] : 0;
    }

    /**
     * Text only: a message containing nothing but tool calls is not an answer to the user.
     *
     * @param list<MessageInterface> $messages
     */
    private function lastAnswerIn(array $messages): ?string
    {
        foreach (array_reverse($messages) as $message) {
            // The harness's note closing a failed turn (FailedTurn) is not an answer of the model.
            $text = $message instanceof AssistantMessage && !FailedTurn::is($message) ? trim($message->asText() ?? '') : '';
            if ('' !== $text) {
                return mb_strimwidth($text, 0, self::MAX_LAST_ANSWER_CHARS, '… [cut]');
            }
        }

        return null;
    }

    /**
     * @param list<MessageInterface> $messages
     */
    private function summaryPrompt(?string $previousSummary, array $messages): string
    {
        $transcript = array_map(static function (MessageInterface $message): string {
            $text = MessageText::of($message);
            if ($message instanceof ToolCallMessage) {
                $text = mb_strimwidth($text, 0, self::MAX_TOOL_RESULT_CHARS, '… [cut]');
            }

            return MessageText::label($message).' : '.$text;
        }, $messages);

        return $this->translator->trans('summary.request', [
            // ICU cannot test for an empty string: pass an explicit selector.
            'has_previous' => null === $previousSummary ? 'no' : 'yes',
            'previous' => $previousSummary ?? '',
            'transcript' => implode("\n\n", $transcript),
        ], 'prompts');
    }

    /**
     * @return list<MessageInterface>
     */
    private function messages(MessageBag $conversation): array
    {
        return array_values(array_filter($conversation->getMessages(), static fn (MessageInterface $m): bool => !$m instanceof SystemMessage));
    }

    /**
     * @return list<Compaction>
     */
    private function recordedHistory(MessageBag $conversation): array
    {
        $history = $conversation->getMetadata()->get(self::HISTORY_KEY);

        return \is_array($history) ? array_values(array_filter(array_map(
            static fn (mixed $entry): ?Compaction => \is_array($entry) ? Compaction::fromArray($entry) : null,
            $history,
        ))) : [];
    }

    private function covered(MessageBag $conversation): int
    {
        $state = $conversation->getMetadata()->get(self::METADATA_KEY);

        return \is_array($state) && \is_int($state['covered'] ?? null) ? $state['covered'] : 0;
    }
}
