<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * The OpenRouter account's money, in US dollars of credits (GET /api/v1/credits) and what the harness's key spent
 * (GET /api/v1/key). Both answer to the ordinary API key: no management key needed.
 */
final readonly class OpenRouterBalance
{
    public function __construct(
        /** Credits ever bought. */
        public float $totalCredits,
        /** Credits ever spent, every key of the account. */
        public float $totalUsage,
        /** Spent by this key since the start of the month (UTC). */
        public ?float $keyMonthlyUsage = null,
        /** The key's own spending limit; null: none. */
        public ?float $keyLimit = null,
        public ?float $keyLimitRemaining = null,
    ) {
    }

    public function remaining(): float
    {
        return $this->totalCredits - $this->totalUsage;
    }
}
