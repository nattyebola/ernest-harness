<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * The providers of a model the admin page "OpenRouter" averages a turn over: a model has
 * many providers whose prices spread widely, the cheapest often quantized, slow or rarely up. Every criterion is a
 * filter of the page, set by default to app.provider_filter; 0 turns a limit off.
 */
final readonly class ProviderFilter
{
    /** Tiers sold dearer for speed or precedence: their price is not the model's. */
    private const array PREMIUM_TIERS = ['fast', 'priority'];

    public function __construct(
        /** Fewest bits per weight (fp4 = 4, fp8 = 8, bf16 = 16); 0: any. A provider that does not say passes. */
        public int $minimumBits = 8,
        /** Lowest share of the last day's minutes up, in percent; 0: any. */
        public float $minimumUptime = 99.0,
        /** Longest turn estimated from the provider's medians, in seconds; 0: any (and no statistics needed). */
        public float $maximumSeconds = 25.0,
        /** Whether the "fast" and "priority" tiers count. */
        public bool $premiumTiers = false,
    ) {
    }

    /**
     * Why this provider is set aside; null: it is kept. A provider without tools never is: the terminal needs them.
     *
     * @return 'tools'|'quantization'|'tier'|'uptime'|'statistics'|'duration'|null
     */
    public function refusal(OpenRouterEndpoint $endpoint, TurnProfile $profile): ?string
    {
        if (!$endpoint->supports('tools')) {
            return 'tools';
        }
        $bits = $this->bits($endpoint->quantization);
        if ($this->minimumBits > 0 && null !== $bits && $bits < $this->minimumBits) {
            return 'quantization';
        }
        // "deepinfra/fp8/priority", "anthropic/fast": the tier is a segment of the tag after the provider's slug.
        if (!$this->premiumTiers && [] !== array_intersect(\array_slice(explode('/', $endpoint->tag), 1), self::PREMIUM_TIERS)) {
            return 'tier';
        }
        if ($this->minimumUptime > 0 && ($endpoint->uptimeLastDay ?? 0.0) < $this->minimumUptime) {
            return 'uptime';
        }
        if ($this->maximumSeconds > 0) {
            $seconds = $profile->estimatedSeconds($endpoint);
            if (null === $seconds) {
                return 'statistics';
            }
            if ($seconds > $this->maximumSeconds) {
                return 'duration';
            }
        }

        return null;
    }

    /**
     * One turn averaged over the providers this filter keeps.
     *
     * @param list<OpenRouterEndpoint> $endpoints
     */
    public function means(array $endpoints, TurnProfile $profile): ProviderMeans
    {
        $offered = 0;
        $costs = $seconds = $latencies = $throughputs = [];
        foreach ($endpoints as $endpoint) {
            $offered += (int) $endpoint->supports('tools');
            if (null !== $this->refusal($endpoint, $profile)) {
                continue;
            }
            $costs[] = $profile->cost($endpoint->pricing);
            $estimate = $profile->estimatedSeconds($endpoint);
            if (null !== $estimate) {
                $seconds[] = $estimate;
                $latencies[] = $endpoint->latency();
                $throughputs[] = $endpoint->throughput();
            }
        }

        return new ProviderMeans(\count($costs), $offered, $this->mean($costs), $this->mean($seconds), $this->mean($latencies), $this->mean($throughputs));
    }

    /**
     * Bits per weight of a quantization ("fp8" 8, "mxfp4" 4, "bf16" 16); null: not said ("unknown").
     */
    private function bits(?string $quantization): ?int
    {
        return null !== $quantization && 1 === preg_match('/(\d+)$/', $quantization, $matches) ? (int) $matches[1] : null;
    }

    /**
     * @param list<float|null> $values a null (a variable price) makes the mean unknown
     */
    private function mean(array $values): ?float
    {
        return [] === $values || \in_array(null, $values, true) ? null : array_sum($values) / \count($values);
    }
}
