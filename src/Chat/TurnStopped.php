<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * The turn was stopped: thrown by TurnRunner once the agent's execution is cancelled, so that the caller
 * closes the turn like any other that ended without an answer.
 */
final class TurnStopped extends \RuntimeException
{
    /**
     * @param string $kind TurnFailure::STOPPED (the user) or TurnFailure::MODEL_OFF (an admin turned the connector off)
     */
    public function __construct(public readonly string $kind = TurnFailure::STOPPED)
    {
        parent::__construct('The turn was stopped ('.$kind.').');
    }
}
