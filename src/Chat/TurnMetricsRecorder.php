<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\Turn;
use App\Entity\TurnMetrics;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use App\SystemPrompt\SentSystemPrompt;
use App\SystemPrompt\SystemPrompts;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Writes one TurnMetrics row per turn TurnRunner ran, from what the turn stored in the history (model calls, tool
 * calls, retries, tokens): the same figures whether the turn answered or failed half-way. A turn of the site that
 * never reached TurnRunner gets one too (recordUnrun()).
 *
 * Account and turn: the ones the worker is processing (CurrentConversation), none from the console.
 */
final readonly class TurnMetricsRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageStoreInterface $store,
        private CurrentConversation $current,
        private ModelSelection $selection,
        private SystemPrompts $systemPrompts,
        private SentSystemPrompt $sentPrompt,
        private ModelCatalog $catalog,
        private ClockInterface $clock,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public function record(TurnRequest $request, \DateTimeImmutable $startedAt, int $durationMs, string $outcome): void
    {
        try {
            $modelCalls = 0;
            $toolCalls = 0;
            $retries = [];
            $prompt = $completion = $cached = null;
            foreach (\array_slice($this->store->load($request->conversationId)->getMessages(), $request->storedBefore) as $message) {
                if (null !== ($guard = TurnRetry::guardOf($message))) {
                    $retries[] = $guard;
                } elseif ($message instanceof AssistantMessage && !FailedTurn::is($message)) {
                    ++$modelCalls;
                    $toolCalls += \count($message->getToolCalls());
                    $usage = $message->getMetadata()->get('token_usage');
                    if ($usage instanceof TokenUsageInterface) {
                        $prompt = ($prompt ?? 0) + ($usage->getPromptTokens() ?? 0);
                        $completion = ($completion ?? 0) + ($usage->getCompletionTokens() ?? 0);
                        $cached = null === $usage->getCachedTokens() ? $cached : ($cached ?? 0) + $usage->getCachedTokens();
                    }
                }
            }
            $conversation = $this->current->get();
            $turnId = $conversation instanceof Conversation ? $this->current->turnId() : null;
            // A worker frozen for too long, taken for a dead one, ends its turn after all: the reaper's row, written
            // without the turn's figures, gives way to this one (one row per turn).
            if (null !== $turnId) {
                foreach ($this->entityManager->getRepository(TurnMetrics::class)->findBy(['turnId' => $turnId]) as $guess) {
                    $this->entityManager->remove($guess);
                }
            }

            $this->entityManager->persist(new TurnMetrics(
                startedAt: $startedAt,
                durationMs: $durationMs,
                connector: $request->connector,
                // The connector may have been deleted during the turn.
                model: $this->selection->model() ?? '',
                outcome: $outcome,
                modelCalls: $modelCalls,
                toolCalls: $toolCalls,
                retries: $retries,
                promptTokens: $prompt,
                completionTokens: $completion,
                cachedTokens: $cached,
                userId: $conversation?->getOwner()->getId(),
                conversationId: $request->conversationId,
                turnId: $turnId,
                // The one the turn's first call sent; resolved now (in its language, frozen prompts included) only for
                // a turn that never reached the model.
                systemPrompt: $this->systemPrompts->remember($this->sentPrompt->text() ?? $this->systemPrompts->effective($request->connector, $request->locale)),
            ));
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            // Missing figures must never break a turn (nor hide the error that ended it).
            $this->logger->warning('Turn metrics not recorded ({connector}, {outcome}): {error}', ['connector' => $request->connector, 'outcome' => $outcome, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A turn of the site that ended without TurnRunner: stopped while queued, its model turned
     * off or taken away, an orphan. No model call to count; its start is when it was sent, its duration until now.
     *
     * @param string $outcome TurnOutcome::STOPPED, MODEL_OFF or FAILED
     */
    public function recordUnrun(Turn $turn, string $outcome): void
    {
        $conversation = $turn->getConversation();
        $queuedAt = $turn->getQueuedAt();
        try {
            $connector = $conversation->getConnector();
            try {
                $model = $this->catalog->modelOf($connector);
            } catch (\Throwable) {
                // Its connector was deleted, or has no model any more.
                $model = '';
            }
            $this->entityManager->persist(new TurnMetrics(
                startedAt: $queuedAt,
                durationMs: max(0, (int) round(((float) $this->clock->now()->format('U.u') - (float) $queuedAt->format('U.u')) * 1000)),
                connector: $connector,
                model: $model,
                outcome: $outcome,
                modelCalls: 0,
                toolCalls: 0,
                retries: [],
                userId: $conversation->getOwner()->getId(),
                conversationId: $conversation->getId(),
                turnId: $turn->getId(),
            ));
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('Turn metrics not recorded ({connector}, {outcome}): {error}', ['connector' => $conversation->getConnector(), 'outcome' => $outcome, 'error' => $e->getMessage()]);
        }
    }
}
