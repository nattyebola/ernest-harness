<?php

declare(strict_types=1);

namespace App\Clock;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * The application's clock, whose sleep() always lasts as long as asked.
 *
 * In the Messenger worker, `messenger:consume --keepalive` raises a SIGALRM every 30 s (compose.yaml, its heartbeat:
 * WorkerHeartbeatListener). A signal cuts PHP's sleep() and usleep() short, so a 429 waited out by
 * OpenRouterRateLimitedClient would be sent again too soon. Here the sleep resumes until its deadline.
 *
 * The deadline is read on the decorated clock, in whole microseconds: a MockClock (tests) advances by exactly what it
 * is asked, so the loop ends after one sleep.
 */
#[AsDecorator('clock')]
final readonly class UninterruptedClock implements ClockInterface
{
    public function __construct(
        #[AutowireDecorated]
        private ClockInterface $inner,
    ) {
    }

    public function now(): DatePoint
    {
        $now = $this->inner->now();

        return $now instanceof DatePoint ? $now : DatePoint::createFromInterface($now);
    }

    public function sleep(float|int $seconds): void
    {
        $deadline = $this->microseconds() + (int) round($seconds * 1E6);

        while (0 < $left = $deadline - $this->microseconds()) {
            $this->inner->sleep($left / 1E6);
        }
    }

    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        return new self($this->inner->withTimeZone($timezone));
    }

    private function microseconds(): int
    {
        return (int) $this->inner->now()->format('Uu');
    }
}
