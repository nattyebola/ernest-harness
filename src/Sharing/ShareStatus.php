<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * One account's share of the common envelope this month, and what every account used together, in tokens.
 */
final readonly class ShareStatus
{
    /** From this ratio of the share, the gauge warns. */
    public const float ALERT = 0.8;

    public function __construct(
        public int $used,
        public int $share,
        public int $totalUsed,
        public int $envelope,
    ) {
    }

    public function ratio(): float
    {
        return $this->share > 0 ? $this->used / $this->share : 1.0;
    }

    public function spent(): bool
    {
        return $this->used >= $this->share;
    }

    public function nearlySpent(): bool
    {
        return $this->ratio() >= self::ALERT;
    }

    public function left(): int
    {
        return max(0, $this->share - $this->used);
    }
}
