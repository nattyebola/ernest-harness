<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * One turn of a model averaged over the providers a ProviderFilter keeps (admin page "OpenRouter").
 */
final readonly class ProviderMeans
{
    public function __construct(
        /** Providers kept. */
        public int $kept,
        /** Providers serving the model with tools. */
        public int $offered,
        /** List price of one turn in US dollars; null: no provider kept (or a variable price). */
        public ?float $cost,
        /** Estimated duration of one turn in seconds; null: no kept provider has statistics. */
        public ?float $seconds,
        /** Median time to first token, in milliseconds. */
        public ?float $latency,
        /** Median tokens per second. */
        public ?float $throughput,
    ) {
    }
}
