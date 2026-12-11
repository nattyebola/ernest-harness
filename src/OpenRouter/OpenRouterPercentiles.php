<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * Percentiles of a provider's statistic over the last 30 minutes (latency in ms, throughput in tokens per second).
 */
final readonly class OpenRouterPercentiles
{
    public function __construct(
        public ?float $p50 = null,
        public ?float $p90 = null,
    ) {
    }
}
