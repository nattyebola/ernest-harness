<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\Turn;
use App\Repository\TurnRepository;

/**
 * Stops a conversation's turn, running or queued: the composer's Stop button and an admin turning a connector off. A
 * queued turn ends at once and leaves the queue (a worker that picks its message up skips it); a running one ends on
 * the worker's side, at its next check (TurnRunner: its model call cut, its command interrupted).
 */
final readonly class TurnStopper
{
    public function __construct(
        private TurnRepository $turns,
        private TurnCloser $closer,
        private OrphanTurnReaper $reaper,
        private LivePublisher $live,
    ) {
    }

    /**
     * @param string $kind TurnFailure::STOPPED (the user) or TurnFailure::MODEL_OFF (an admin)
     *
     * @return bool whether the conversation had a turn to stop
     */
    public function stop(Conversation $conversation, string $kind = TurnFailure::STOPPED): bool
    {
        // A dead worker would never read the request: its turn ends here, rather than at the reaper's next run.
        if ($this->reaper->reapSilent($conversation) > 0) {
            return true;
        }
        $turn = $this->turns->active($conversation->getId());
        if (!$turn instanceof Turn) {
            return false;
        }
        $this->turns->requestStop($turn->getId(), $kind);
        // Still queued: ended here. Taken by a worker meanwhile (the update finds it running): the worker reads the
        // stop request and ends it.
        $this->closer->endUnrun($turn, $kind, [TurnStatus::Queued]);

        return true;
    }

    /**
     * An admin turned the connector off: every turn on it stops, and the pages of their conversations are
     * told (the running turns end later, signalled by the worker).
     */
    public function stopTurnsOn(string $connector): void
    {
        foreach ($this->turns->conversationsActiveOn($connector) as $conversation) {
            $this->stop($conversation, TurnFailure::MODEL_OFF);
            $this->live->refresh($conversation, LivePublisher::CONVERSATION);
        }
    }
}
