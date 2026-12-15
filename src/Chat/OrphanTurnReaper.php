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
 * "thinking…" and its conversation busy. Orphan = running without a heartbeat for TurnHeartbeat::SILENCE seconds. The
 * turn fails and its history is closed (TurnCloser); its Messenger message is left alone: Messenger hands it out again
 * after redeliver_timeout (an hour) and the handler skips it, its turn no longer queued (nothing in "Failures").
 *
 * Looked for by the worker between two messages (OrphanTurnReaperListener), and in one conversation by whatever its
 * orphan would hold up: a new message, a stop, a deletion (reapSilent()).
 *
 * Lost turns too: a turn still queued LOST_AFTER seconds after it was sent, while the worker finds no message to handle,
 * will never be taken (its message could not be read and went to "failed", or was deleted there). Never read from
 * Messenger's tables: the worker being idle says the queue is empty.
 *
 * Also deletes the turns that ended more than a day ago, their question with them (KEEP_ENDED).
 */
final readonly class OrphanTurnReaper
{
    // More than the worker's idle wait (get_notify_timeout, config/packages/messenger.yaml), so that a message sent
    // during that wait is never taken for lost.
    public const int LOST_AFTER = 15;
    // An ended turn's row holds its question and its failure: kept a day.
    public const int KEEP_ENDED = 86400;

    public function __construct(
        private TurnRepository $turns,
        private TurnCloser $closer,
        private ClockInterface $clock,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $idle the worker has found no message to handle for a few seconds (OrphanTurnReaperListener): a turn
     *                   queued for long has lost its message
     *
     * @return int number of orphaned or lost turns handled
     */
    public function reap(bool $idle = false): int
    {
        $reaped = $this->reapSilent();
        // A message is claimed within milliseconds of being handed out, and this worker has been idle for seconds: no
        // other one holds it. Only while still queued: a worker claiming it right now keeps it.
        foreach ($idle ? $this->turns->queuedBefore($this->secondsAgo(self::LOST_AFTER)) : [] as $turn) {
            if ($this->closer->endUnrun($turn, TurnFailure::FAILED, [TurnStatus::Queued])) {
                ++$reaped;
                $this->log('Queued turn {turn} (conversation {conversation}) failed: its message never reached a worker.', $turn);
            }
        }
        $this->turns->deleteEndedBefore($this->secondsAgo(self::KEEP_ENDED));

        return $reaped;
    }

    /**
     * The orphans, or a conversation's.
     *
     * @return int number of orphaned turns handled
     */
    public function reapSilent(?Conversation $conversation = null): int
    {
        $limit = $this->secondsAgo((int) TurnHeartbeat::SILENCE);
        $reaped = 0;
        foreach ($this->turns->silentSince($limit, $conversation?->getId()) as $turn) {
            if ($this->closer->endUnrun($turn, TurnFailure::FAILED, silentSince: $limit)) {
                ++$reaped;
                $this->log('Orphaned turn {turn} (conversation {conversation}) failed: no heartbeat from its worker.', $turn);
            }
        }

        return $reaped;
    }

    private function secondsAgo(int $seconds): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d seconds', $seconds));
    }

    private function log(string $message, Turn $turn): void
    {
        $this->logger->warning($message, ['turn' => $turn->getId(), 'conversation' => $turn->getConversation()->getId()->toRfc4122()]);
    }
}
