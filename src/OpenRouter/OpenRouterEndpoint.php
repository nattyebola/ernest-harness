<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One provider serving a model on OpenRouter (GET /api/v1/models/{id}/endpoints).
 * Latency and throughput are only given to an authenticated request, over the last 30 minutes.
 */
final readonly class OpenRouterEndpoint
{
    /**
     * @param list<string> $supportedParameters request parameters this provider accepts ("tools"…)
     */
    public function __construct(
        #[SerializedName('provider_name')]
        public string $providerName,
        /** Provider slug, the one OpenRouter's routing option (and a connector's providers) expects. */
        public string $tag,
        public OpenRouterPricing $pricing = new OpenRouterPricing(),
        /** "fp8", "int4"…; "unknown" when the provider does not say. */
        public ?string $quantization = null,
        #[SerializedName('context_length')]
        public ?int $contextLength = null,
        /** Share of the last day's minutes where most requests succeeded, in percent. */
        #[SerializedName('uptime_last_1d')]
        public ?float $uptimeLastDay = null,
        // Objects, not #[SerializedPath('[latency_last_30m][p50]')]: OpenRouter sends null for the whole object,
        // and the path cannot be read through a null.
        /** Time to first token, in milliseconds. */
        #[SerializedName('latency_last_30m')]
        public ?OpenRouterPercentiles $latencyLast30m = null,
        /** Tokens per second. */
        #[SerializedName('throughput_last_30m')]
        public ?OpenRouterPercentiles $throughputLast30m = null,
        #[SerializedName('supported_parameters')]
        public array $supportedParameters = [],
    ) {
    }

    /**
     * What the harness reads of an entry of GET /api/v1/models/{id}/endpoints (OpenRouterPayloads): the constructor's
     * fields, nullable ones included (OpenRouter sends null, never leaves them out).
     */
    public static function shape(): Assert\Collection
    {
        $percentiles = new Assert\Collection(fields: ['p50' => new Assert\Type('number')], allowExtraFields: true);

        return new Assert\Collection(fields: [
            'provider_name' => [new Assert\NotNull(), new Assert\Type('string')],
            'tag' => [new Assert\NotNull(), new Assert\Type('string')],
            'pricing' => [new Assert\NotNull(), OpenRouterPricing::shape()],
            'quantization' => new Assert\Type('string'),
            'context_length' => new Assert\Type('int'),
            'uptime_last_1d' => new Assert\Type('number'),
            'latency_last_30m' => $percentiles,
            'throughput_last_30m' => $percentiles,
            'supported_parameters' => [new Assert\NotNull(), new Assert\Type('list')],
        ], allowExtraFields: true);
    }

    public function supports(string $parameter): bool
    {
        return \in_array($parameter, $this->supportedParameters, true);
    }

    /** Median time to first token, in milliseconds. */
    public function latency(): ?float
    {
        return $this->latencyLast30m?->p50;
    }

    /** Median tokens per second. */
    public function throughput(): ?float
    {
        return $this->throughputLast30m?->p50;
    }
}
