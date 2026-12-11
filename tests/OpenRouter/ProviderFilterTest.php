<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterPercentiles;
use App\OpenRouter\OpenRouterPricing;
use App\OpenRouter\ProviderFilter;
use App\OpenRouter\TurnProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderFilterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function providers(): iterable
    {
        yield 'kept' => ['example', 'fp8', null];
        yield 'precision not given' => ['example', 'unknown', null];
        yield 'no precision at all' => ['example', null, null];
        yield 'microscaling' => ['example', 'mxfp4', 'quantization'];
        yield 'nvidia 4 bits' => ['example', 'nvfp4', 'quantization'];
        yield 'integers' => ['example', 'int4', 'quantization'];
        yield 'fast tier' => ['anthropic/fast', 'unknown', 'tier'];
        yield 'priority tier after a precision' => ['deepinfra/fp8/priority', 'fp8', 'tier'];
        yield 'a provider named fast is not a tier' => ['fast', 'fp8', null];
    }

    #[DataProvider('providers')]
    public function testAProviderIsKeptOrSaysWhy(string $tag, ?string $quantization, ?string $refusal): void
    {
        self::assertSame($refusal, new ProviderFilter()->refusal($this->endpoint($tag, $quantization), new TurnProfile(6_000, 0.0, 600, 2.0)));
    }

    public function testAVariablePriceMakesTheAverageUnknown(): void
    {
        $profile = new TurnProfile(1_000_000, 0.0, 0, 1.0);
        $filter = new ProviderFilter(0, 0.0, 0.0, true);

        $means = $filter->means([$this->endpoint('a', null, '0.000001'), $this->endpoint('b', null, '0.000003')], $profile);
        self::assertEqualsWithDelta(2.0, $means->cost, 1e-9);
        self::assertSame([2, 2], [$means->kept, $means->offered]);
        self::assertNull($filter->means([$this->endpoint('a', null, '0.000001'), $this->endpoint('router', null, '-1')], $profile)->cost);
    }

    private function endpoint(string $tag, ?string $quantization, string $prompt = '0.000001'): OpenRouterEndpoint
    {
        return new OpenRouterEndpoint($tag, $tag, new OpenRouterPricing($prompt, '0.000004'), $quantization, null, 100.0, new OpenRouterPercentiles(p50: 500.0), new OpenRouterPercentiles(p50: 100.0), ['tools']);
    }
}
