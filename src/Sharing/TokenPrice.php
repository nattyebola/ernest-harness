<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * What one token costs, real price (fee and VAT included): an estimate to show tokens in dollars too.
 */
final readonly class TokenPrice
{
    /** Average of the paid calls of the last 30 days: cache and read/written mix as they really were. */
    public const string AVERAGE = 'average';
    /** No recent call: input price of the selected OpenRouter model (cheapest provider), cache ignored. */
    public const string MODEL = 'model';

    public function __construct(
        public float $perToken,
        public string $source,
    ) {
    }

    public function of(int $tokens): float
    {
        return $tokens * $this->perToken;
    }

    public function perMillion(): float
    {
        return $this->perToken * 1_000_000;
    }
}
