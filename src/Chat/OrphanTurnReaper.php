<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\Turn;
use App\Repository\TurnRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Orphaned turns: a worker killed mid-turn (restart, crash) leaves its turn running in the turn table, its bubble on
 * "thinking…". Orphan = running without a heartbeat for TurnHeartbeat::SILENCE seconds (seen in under two minutes).
 * The turn fails; its Messenger message is left alone: Messenger hands it out again after redeliver_timeout (an hour)
 * and the handler skips it, its turn no longer queued (nothing in "Failures").
 *
 * Its history is closed (FailedTurn) only when the conversation's lock is free: another worker may be running the
 * conversation's next turn, whose history must not be touched; the failure then shows as the turn's note. A dead
 * worker's lock has expired by then (ConversationLocks::TTL, refreshed with the heartbeat). The conversation's next
 * turn also closes it, before it starts (reapIn()): with one worker, the reaper only runs between two messages.
 *
 * Lost turns too: a turn still queued SILENCE seconds after it was sent, while the worker finds no message to handle,
 * will never be taken (its message could not be read and went to "failed", or was deleted there). Never read from
 * Messenger's tables: the worker being idle says the queue is empty.
 *
 * Also deletes the turns that ended more than a day ago, their question with them (KEEP_ENDED).
 */
final readonly class OrphanTurnReaper
{
    // An ended turn's row holds its question and its failure note: kept a day.
    public const int KEEP_ENDED = 86400;

    public function __construct(
        private TurnRepository $turns,
        private TurnProgress $progress,
        private ConversationLocks $locks,
        private LivePublisher $live,
        private TurnQueuePublisher $queue,
        private FailedTurn $failedTurn,
        private TurnMetricsRecorder $metrics,
        private ClockInterface $clock,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $idle the worker found no message to handle: a turn queued for long has lost its message
     *
     * @return int number of orphaned or lost turns handled
     */
    public function reap(bool $idle = false): int
    {
        $now = $this->clock->now();
        $reaped = 0;
        foreach ($this->turns->silentSince($this->silenceLimit()) as $turn) {
            $lock = $this->locks->of($turn->getConversation()->getId());
            $conversationFree = $lock->acquire();

            try {
                $reaped += $this->fail($turn, closeHistory: $conversationFree) ? 1 : 0;
            } finally {
                if ($conversationFree) {
                    $lock->release();
                }
            }
        }
        if ($idle) {
            // SILENCE again: a message is claimed within milliseconds of being handed out, the margin is generous.
            foreach ($this->turns->queuedBefore($this->silenceLimit()) as $turn) {
                $reaped += $this->failLost($turn) ? 1 : 0;
            }
        }

        if ($reaped > 0) {
            // The orphan no longer counts as running: every waiting turn moves up without waiting for the next pickup.
            $this->queue->waiting();
        }
        $this->turns->deleteEndedBefore($now->modify(\sprintf('-%d seconds', self::KEEP_ENDED)));

        return $reaped;
    }

    /**
     * The orphans of a conversation whose next turn holds the lock (AgentTurnHandler): closed in the history before
     * that turn starts, not after it on a history left open.
     */
    public function reapIn(Conversation $conversation): void
    {
        $reaped = false;
        foreach ($this->turns->silentSince($this->silenceLimit(), $conversation->getId()) as $turn) {
            $reaped = $this->fail($turn, closeHistory: true) || $reaped;
        }
        if ($reaped) {
            $this->queue->waiting();
        }
    }

    private function silenceLimit(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d seconds', (int) TurnHeartbeat::SILENCE));
    }

    /**
     * @param bool $closeHistory the conversation's lock is held: no other turn writes its history
     */
    private function fail(Turn $turn, bool $closeHistory): bool
    {
        $conversation = $turn->getConversation();
        // Started: the question was very likely saved before the worker died (it is saved first).
        $question = null === $turn->getStoredBefore() ? $turn->getQuestion() : null;
        // The verdict first, in one conditional update: a worker that beats again meanwhile keeps its turn.
        if (!$this->progress->finish($turn->getId(), TurnStatus::Failed, new TurnFailure(TurnFailure::FAILED, $question))) {
            return false;
        }
        // Question stored: the history closes the turn itself, and the thread shows it as the failure note.
        if ($closeHistory && $this->failedTurn->close($conversation->getId(), $turn->getStoredBefore(), TurnFailure::FAILED, $conversation->getOwner()->getLocale())) {
            $this->progress->finish($turn->getId(), TurnStatus::Failed, null, [TurnStatus::Failed]);
        }
        $this->metrics->recordUnrun($conversation, $turn->getId(), $turn->getQueuedAt(), TurnOutcome::FAILED);
        $this->live->refresh($conversation, LivePublisher::CONVERSATION);
        $this->logger->warning(\sprintf('Orphaned turn %s (conversation %s) failed: no heartbeat for %d s.', $turn->getId(), $conversation->getId()->toRfc4122(), (int) TurnHeartbeat::SILENCE));

        return true;
    }

    private function failLost(Turn $turn): bool
    {
        // Only while still queued: a worker claiming it right now keeps it.
        if (!$this->progress->finish($turn->getId(), TurnStatus::Failed, new TurnFailure(TurnFailure::FAILED, $turn->getQuestion()), [TurnStatus::Queued])) {
            return false;
        }
        $conversation = $turn->getConversation();
        $this->metrics->recordUnrun($conversation, $turn->getId(), $turn->getQueuedAt(), TurnOutcome::FAILED);
        $this->live->refresh($conversation, LivePublisher::CONVERSATION);
        $this->logger->warning(\sprintf('Queued turn %s (conversation %s) failed: its message never reached a worker.', $turn->getId(), $conversation->getId()->toRfc4122()));

        return true;
    }
}
