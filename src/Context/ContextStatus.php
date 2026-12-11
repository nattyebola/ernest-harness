<?php

declare(strict_types=1);

namespace App\Context;

/**
 * Snapshot of a conversation's context: what would be sent to the model if it were called now.
 */
final readonly class ContextStatus
{
    public function __construct(
        public int $estimatedTokens,
        public int $window,
        public int $limit,
        public int $coveredMessages,
        public int $totalMessages,
    ) {
    }

    public function ratio(): float
    {
        return $this->estimatedTokens / $this->window;
    }

    public function overThreshold(): bool
    {
        return $this->estimatedTokens > $this->limit;
    }
}
