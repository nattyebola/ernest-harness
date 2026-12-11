<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\Energy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Energy of model calls as minutes of oven on, with the configured estimate (app.energy).
 */
final class EnergyTest extends KernelTestCase
{
    public function testTokensBecomeWattHoursThenMinutesOfAnOven(): void
    {
        $energy = self::getContainer()->get(Energy::class);

        // 0.3 Wh per 1,000 tokens; a 1,200 W oven uses 20 Wh a minute.
        self::assertEqualsWithDelta(3.0, $energy->wattHours(10_000), 1e-9);
        self::assertEqualsWithDelta(0.15, $energy->ovenMinutes(10_000), 1e-9);
        self::assertSame(0.0, $energy->ovenMinutes(0));
    }
}
