<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * What is left of the common envelope this month, and where the month's pace leads by its last day.
 */
final readonly class Forecast
{
    /** Below a day of the month, the pace says nothing yet: no projection. */
    private const int MIN_ELAPSED_SECONDS = 86_400;

    public function __construct(
        public int $envelope,
        public int $used,
        public \DateTimeImmutable $monthStart,
        public \DateTimeImmutable $monthEnd,
        public \DateTimeImmutable $now,
        public ?TokenPrice $price,
    ) {
    }

    public function left(): int
    {
        return max(0, $this->envelope - $this->used);
    }

    /**
     * Tokens used by the end of the month at this month's pace; null when too early or nothing used yet.
     */
    public function projectedUse(): ?int
    {
        $elapsed = $this->now->getTimestamp() - $this->monthStart->getTimestamp();
        if (0 === $this->used || $elapsed < self::MIN_ELAPSED_SECONDS) {
            return null;
        }
        $length = $this->monthEnd->getTimestamp() - $this->monthStart->getTimestamp();

        return (int) round($this->used * $length / $elapsed);
    }

    /**
     * What should still be left on the month's last day at this pace; null without projection or when the
     * envelope runs out before (emptyOn()).
     */
    public function leftAtMonthEnd(): ?int
    {
        $projected = $this->projectedUse();

        return null === $projected || $projected >= $this->envelope ? null : $this->envelope - $projected;
    }

    /**
     * When the envelope runs out at this pace, if before the end of the month; null otherwise.
     */
    public function emptyOn(): ?\DateTimeImmutable
    {
        $projected = $this->projectedUse();
        if (null === $projected || $projected < $this->envelope) {
            return null;
        }
        $elapsed = $this->now->getTimestamp() - $this->monthStart->getTimestamp();

        // Already spent: now; otherwise the day the pace reaches the envelope.
        return $this->used >= $this->envelope ? $this->now : $this->monthStart->modify('+'.(int) round($this->envelope / $this->used * $elapsed).' seconds');
    }

    /**
     * True when the month is too young to project (some use, less than a day).
     */
    public function tooEarly(): bool
    {
        return $this->used > 0 && null === $this->projectedUse();
    }
}
