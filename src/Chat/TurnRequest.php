<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\Uid\UuidV7;

/**
 * One turn to run (TurnRunner::run()), as its caller describes it.
 */
final readonly class TurnRequest
{
    /**
     * @param string $connector    the connector's key (ModelCatalog name): its model answers the turn
     * @param int    $storedBefore messages stored before the turn: where it starts in the history
     */
    public function __construct(
        public string $connector,
        public UuidV7 $conversationId,
        public UserMessage $question,
        public int $storedBefore,
        public string $locale,
        public string $timezone,
    ) {
    }
}
