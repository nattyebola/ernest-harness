<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * Where a turn sent from the site stands (App\Entity\Turn).
 */
enum TurnStatus: string
{
    // Sent, waiting for a worker.
    case Queued = 'queued';
    // Taken by a worker, which beats until it ends.
    case Running = 'running';
    case Finished = 'finished';
    // Ended without an answer: an error, a full context, a sharing limit, an orphan.
    case Failed = 'failed';
    // Stopped by the user or by an admin turning its connector off, queued or running.
    case Stopped = 'stopped';

    /**
     * The status a turn ends with, from the kind of its failure (TurnFailure), null when it answered.
     */
    public static function endedBy(?string $failure): self
    {
        return match ($failure) {
            null => self::Finished,
            TurnFailure::STOPPED, TurnFailure::MODEL_OFF => self::Stopped,
            default => self::Failed,
        };
    }

    public function isActive(): bool
    {
        return \in_array($this, self::active(), true);
    }

    /**
     * @return list<self> queued or running: the conversation is busy
     */
    public static function active(): array
    {
        return [self::Queued, self::Running];
    }
}
