<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterPercentiles;
use App\OpenRouter\OpenRouterPricing;
use App\OpenRouter\TurnProfile;
use PHPUnit\Framework\TestCase;

final class TurnProfileTest extends TestCase
{
    public function testATurnCostsItsInputItsCachedInputAndItsOutput(): void
    {
        $turn = new TurnProfile(10_000, 0.25, 1_000, 2.0);

        // 7,500 × 2 $ + 2,500 × 0.5 $ + 1,000 × 8 $, per million tokens.
        self::assertEqualsWithDelta(0.02425, $turn->cost(new OpenRouterPricing('0.000002', '0.000008', '0.0000005')), 1e-12);
        // No cache price: the cached tokens are paid as input.
        self::assertEqualsWithDelta(0.028, $turn->cost(new OpenRouterPricing('0.000002', '0.000008')), 1e-12);
        self::assertNull($turn->cost(new OpenRouterPricing('-1', '-1')), 'A variable price (routers).');
    }

    public function testATurnAtAProviderLastsWhatItsMediansSuggest(): void
    {
        $fast = new OpenRouterEndpoint('Example Cloud', 'example-cloud', latencyLast30m: new OpenRouterPercentiles(p50: 500.0), throughputLast30m: new OpenRouterPercentiles(p50: 100.0));

        // 2 calls × 0.5 s to the first token, then 1,000 tokens at 100 per second; a measured duration is the model's,
        // not the provider's.
        self::assertEqualsWithDelta(11.0, new TurnProfile(10_000, 0.0, 1_000, 2.0)->estimatedSeconds($fast), 1e-9);
        self::assertEqualsWithDelta(11.0, new TurnProfile(10_000, 0.0, 1_000, 2.0, 4.2)->estimatedSeconds($fast), 1e-9);
        self::assertNull(new TurnProfile(10_000, 0.0, 1_000, 2.0)->estimatedSeconds(new OpenRouterEndpoint('Example Cloud', 'example-cloud')), 'No statistics.');
    }
}
