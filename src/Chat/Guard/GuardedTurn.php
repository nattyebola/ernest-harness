<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use Symfony\AI\Platform\Message\MessageBag;

/**
 * What a guard sees of the turn it checks.
 */
final readonly class GuardedTurn
{
    public function __construct(
        // Every text of the last agent call (its tool rounds included), as streamed.
        public string $text,
        // The whole stored conversation, this turn included.
        public MessageBag $conversation,
        // Number of messages stored before this turn: where the turn starts in $conversation.
        public int $turnStart,
    ) {
    }
}
