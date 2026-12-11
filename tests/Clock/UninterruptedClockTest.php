<?php

declare(strict_types=1);

namespace App\Tests\Clock;

use App\Clock\UninterruptedClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The worker's SIGALRM (messenger:consume --keepalive) must not shorten a sleep: a 429 waited out would be sent again
 * too soon (OpenRouterRateLimitedClient). That the container's clock is this one, PHPStan proves from the container.
 */
final class UninterruptedClockTest extends TestCase
{
    public function testASleepCutShortByASignalResumesUntilItsDeadline(): void
    {
        $fired = false;
        $async = pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, static function () use (&$fired): void {
            $fired = true;
        });

        try {
            pcntl_alarm(1);
            $start = hrtime(true);
            // NativeClock: sleep(2), cut by the alarm after 1 s, then usleep(0.5 s).
            new UninterruptedClock(new NativeClock())->sleep(2.5);
            $elapsed = (hrtime(true) - $start) / 1E9;
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
            pcntl_async_signals($async);
        }

        self::assertTrue($fired, 'The alarm should have interrupted the sleep.');
        self::assertGreaterThanOrEqual(2.5, $elapsed);
        self::assertLessThan(3.0, $elapsed);
    }

    public function testAMockClockAdvancesByExactlyTheSleep(): void
    {
        $mock = new MockClock('2026-12-05 10:00:00.000000');
        $clock = new UninterruptedClock($mock);

        $clock->sleep(0.3);
        $clock->sleep(1);

        self::assertSame('2026-12-05 10:00:01.300000', $mock->now()->format('Y-m-d H:i:s.u'));
    }

    public function testATimeZoneKeepsTheClockUninterrupted(): void
    {
        $clock = new UninterruptedClock(new MockClock('2026-12-05 10:00:00', 'UTC'))->withTimeZone('Europe/Paris');

        self::assertSame('11:00', $clock->now()->format('H:i'));
    }
}
