<?php

declare(strict_types=1);

namespace App\Chat\Guard;

/**
 * A guard's refusal: the message sent to the model to retry the turn, and what triggered it.
 */
final readonly class GuardRetry
{
    /**
     * @param list<string> $details what the guard found (UngroundedAmounts: the amounts), for the console and the logs
     */
    public function __construct(
        public string $prompt,
        public array $details = [],
    ) {
    }
}
