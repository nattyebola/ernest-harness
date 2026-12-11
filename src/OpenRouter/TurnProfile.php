<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * What one turn of the harness asks of a model, to compare models by what a turn costs and lasts (admin page
 * "OpenRouter"): the typical turn, or the typical turn with what a model's own turns measured (TurnProfiles).
 */
final readonly class TurnProfile
{
    public function __construct(
        public int $inputTokens,
        /** Share of the input tokens read from the provider's cache, 0 to 1. */
        public float $cachedShare,
        public int $outputTokens,
        public float $modelCalls,
        /** Average duration of this model's turns, in seconds; null: not measured, estimated from its providers. */
        public ?float $measuredSeconds = null,
    ) {
    }

    /**
     * List price of one turn in US dollars: input not cached + input cached + output. Without a cache price, cached
     * tokens are paid as input. Null: a variable price (routers).
     */
    public function cost(OpenRouterPricing $pricing): ?float
    {
        if ($pricing->isVariable()) {
            return null;
        }
        $cached = $this->inputTokens * $this->cachedShare;

        return (($this->inputTokens - $cached) * $pricing->promptPerMillion()
            + $cached * ($pricing->cacheReadPerMillion() ?? $pricing->promptPerMillion())
            + $this->outputTokens * $pricing->completionPerMillion()) / 1_000_000;
    }

    /**
     * Duration of one turn at this provider in seconds, from its medians: time to the first token at each model call,
     * then the output at its throughput. Null: no statistics. The measured duration, a model's, is not used here.
     */
    public function estimatedSeconds(OpenRouterEndpoint $endpoint): ?float
    {
        $latency = $endpoint->latency();
        $throughput = $endpoint->throughput();
        if (null === $latency || null === $throughput || $throughput <= 0) {
            return null;
        }

        return $this->modelCalls * $latency / 1000 + $this->outputTokens / $throughput;
    }
}
