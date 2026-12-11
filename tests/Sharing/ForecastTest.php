<?php

declare(strict_types=1);

namespace App\Tests\Sharing;

use App\Sharing\Forecast;
use App\Sharing\TokenPrice;
use PHPUnit\Framework\TestCase;

/**
 * What is left of the shared envelope, and where the month's pace leads (December: 31 days).
 */
final class ForecastTest extends TestCase
{
    private function forecast(int $used, string $now, int $envelope = 10_000_000): Forecast
    {
        return new Forecast(
            $envelope,
            $used,
            new \DateTimeImmutable('2026-12-01 00:00:00 UTC'),
            new \DateTimeImmutable('2027-01-01 00:00:00 UTC'),
            new \DateTimeImmutable($now.' UTC'),
            new TokenPrice(1e-6, TokenPrice::AVERAGE),
        );
    }

    public function testAQuietMonthLeavesTokensOnItsLastDay(): void
    {
        // 1 M tokens in 10 days: 3.1 M by the end of the month, 6.9 M left.
        $forecast = $this->forecast(1_000_000, '2026-12-11 00:00:00');

        self::assertSame(9_000_000, $forecast->left());
        self::assertSame(3_100_000, $forecast->projectedUse());
        self::assertSame(6_900_000, $forecast->leftAtMonthEnd());
        self::assertNull($forecast->emptyOn());
        self::assertEqualsWithDelta(6.9, $forecast->price?->of(6_900_000), 1e-9, 'In dollars too.');
    }

    public function testABusyMonthEmptiesTheEnvelopeBeforeItsEnd(): void
    {
        // 5 M tokens in 10 days: empty after 20 days.
        $forecast = $this->forecast(5_000_000, '2026-12-11 00:00:00');

        self::assertNull($forecast->leftAtMonthEnd());
        self::assertEquals(new \DateTimeImmutable('2026-12-21 00:00:00 UTC'), $forecast->emptyOn());
    }

    public function testNoProjectionBeforeADayNorWithoutUse(): void
    {
        $early = $this->forecast(200_000, '2026-12-01 10:00:00');
        self::assertNull($early->projectedUse());
        self::assertTrue($early->tooEarly());

        $unused = $this->forecast(0, '2026-12-15 00:00:00');
        self::assertNull($unused->projectedUse());
        self::assertFalse($unused->tooEarly(), 'Nothing used: nothing to say.');
        self::assertSame(10_000_000, $unused->left());
    }

    public function testASpentEnvelopeHasNothingLeft(): void
    {
        $forecast = $this->forecast(12_000_000, '2026-12-20 00:00:00');

        self::assertSame(0, $forecast->left());
        self::assertEquals(new \DateTimeImmutable('2026-12-20 00:00:00 UTC'), $forecast->emptyOn());
    }
}
