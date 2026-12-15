<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Turn;
use App\Repository\TurnRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ends a turn. Its row and the note that closes its history (FailedTurn) are written in one transaction: the row is what
 * keeps the conversation busy, so no other turn can start before the history is closed, and a process killed in between
 * leaves neither. Every end is a conditional update: a turn already ended keeps its verdict and its history is not
 * touched (a worker coming back after OrphanTurnReaper, while the conversation's next turn may be running).
 */
final readonly class TurnCloser
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TurnRepository $turns,
        private TurnProgress $progress,
        private FailedTurn $failedTurn,
        private TurnMetricsRecorder $metrics,
        private LivePublisher $live,
        private TurnQueuePublisher $queue,
    ) {
    }

    /**
     * @param ?string          $failure a TurnFailure kind, null when the turn answered
     * @param list<TurnStatus> $from
     *
     * @return bool false when the turn was no longer in one of these statuses (or not silent since then)
     */
    public function close(string $turnId, ?string $failure, array $from = [TurnStatus::Running], ?\DateTimeImmutable $silentSince = null): bool
    {
        return $this->entityManager->getConnection()->transactional(function () use ($turnId, $failure, $from, $silentSince): bool {
            if (!$this->progress->finish($turnId, TurnStatus::endedBy($failure), $failure, $from, $silentSince)) {
                return false;
            }
            $turn = null === $failure ? null : $this->turns->get($turnId);
            if ($turn instanceof Turn) {
                $conversation = $turn->getConversation();
                $this->failedTurn->close($conversation->getId(), $turn->getStoredBefore(), $failure, $conversation->getOwner()->getLocale());
            }

            return true;
        });
    }

    /**
     * Ends a turn that TurnRunner did not run to its end: stopped or lost while queued, its model unavailable, its
     * worker dead. One turn_metrics row, the page signalled, the waiting turns moved up.
     *
     * @param string           $failure a TurnFailure kind
     * @param list<TurnStatus> $from
     */
    public function endUnrun(Turn $turn, string $failure, array $from = [TurnStatus::Running], ?\DateTimeImmutable $silentSince = null): bool
    {
        if (!$this->close($turn->getId(), $failure, $from, $silentSince)) {
            return false;
        }
        $this->metrics->recordUnrun($turn, $failure);
        $this->live->refresh($turn->getConversation(), LivePublisher::CONVERSATION);
        $this->queue->waiting();

        return true;
    }
}
