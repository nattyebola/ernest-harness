<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A conversation turn to process in the background (Messenger worker). Carries its id only: the question and what goes
 * with it are on the turn's row (App\Entity\Turn), so that the worker never works on stale state and a failed message
 * holds nothing of the conversation.
 */
#[AsMessage('async')]
final readonly class AgentTurn
{
    public function __construct(
        public string $turnId,
    ) {
    }
}
