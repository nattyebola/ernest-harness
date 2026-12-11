<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\AI\Platform\Result\ToolCall;

/**
 * What a turn queued or running shows that is not in the message store yet (TurnProgress): its row in the turn table,
 * plus the text being written and the calls announced, kept in turns.cache.
 */
final readonly class TurnState
{
    /**
     * @param list<array{id: string, call: ToolCall}> $tools calls of the current round, announced but not saved yet
     */
    public function __construct(
        public string $turnId,
        public string $question,
        // Number of stored messages when the worker started the turn; null while it waits in the queue.
        // Messages from this index on belong to this turn (Turn component), the others to the thread.
        public ?int $storedBefore,
        public string $text,
        public array $tools,
        // TurnFailure::STOPPED or MODEL_OFF once a stop was asked.
        public ?string $stopRequested = null,
    ) {
    }

    public function started(): bool
    {
        return null !== $this->storedBefore;
    }
}
