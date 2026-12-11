<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Repository\TurnRepository;

/**
 * Stops the turns of a conversation, running or queued: the composer's Stop button and an admin turning a connector
 * off. A queued turn ends at once and leaves the queue (a worker that picks its message up skips
 * it); the running one ends on the worker's side, at its next check (TurnRunner: its model call cut, its command
 * interrupted).
 */
final readonly class TurnStopper
{
    public function __construct(
        private TurnProgress $progress,
        private TurnRepository $turns,
        private LivePublisher $live,
        private TurnQueuePublisher $queue,
        private TurnMetricsRecorder $metrics,
    ) {
    }

    /**
     * @param string $kind TurnFailure::STOPPED (the user) or TurnFailure::MODEL_OFF (an admin)
     *
     * @return bool whether the conversation had a turn to stop
     */
    public function stop(Conversation $conversation, string $kind = TurnFailure::STOPPED): bool
    {
        $turns = $this->turns->active($conversation->getId());
        $leftTheQueue = false;
        foreach ($turns as $turn) {
            $this->progress->requestStop($turn->getId(), $kind);
            // Still queued: ended here. Taken by a worker meanwhile (the update finds it running): the worker reads the
            // stop request and ends it.
            if ($this->endUnrun($conversation, $turn->getId(), $turn->getQuestion(), $turn->getQueuedAt(), $kind, [TurnStatus::Queued])) {
                $leftTheQueue = true;
            }
        }
        if ($leftTheQueue) {
            $this->queue->waiting();
        }

        return [] !== $turns;
    }

    /**
     * An admin turned the connector off: every turn on it stops, and the pages of their conversations are
     * told (the running turns end later, signalled by the worker).
     *
     * @return int conversations whose turns were stopped
     */
    public function stopTurnsOn(string $connector): int
    {
        $stopped = 0;
        foreach ($this->turns->conversationsActiveOn($connector) as $conversation) {
            if ($this->stop($conversation, TurnFailure::MODEL_OFF)) {
                $this->live->refresh($conversation, LivePublisher::CONVERSATION);
                ++$stopped;
            }
        }

        return $stopped;
    }

    /**
     * Ends a turn that never ran because a stop came first (here, or in the worker when it took the turn before the
     * stop could end it). Stopped by the user: nothing to say, they asked. Otherwise the note says why, under the
     * question (never stored: the history has no trace of a turn that never started). One turn_metrics row.
     *
     * @param list<TurnStatus> $from
     */
    public function endUnrun(Conversation $conversation, string $turnId, string $question, \DateTimeImmutable $queuedAt, string $kind, array $from): bool
    {
        if (!$this->progress->finish($turnId, TurnStatus::Stopped, TurnFailure::STOPPED === $kind ? null : new TurnFailure($kind, $question), $from)) {
            return false;
        }
        $this->metrics->recordUnrun($conversation, $turnId, $queuedAt, $kind);

        return true;
    }
}
