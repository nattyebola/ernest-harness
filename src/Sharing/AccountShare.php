<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Entity\User;

/**
 * One account of the envelope this month: its share and what it used, in tokens, and what that cost (real price).
 */
final readonly class AccountShare
{
    public function __construct(
        public User $user,
        public int $share,
        public int $used,
        public float $realCost,
    ) {
    }

    public function ratio(): float
    {
        return $this->share > 0 ? $this->used / $this->share : 1.0;
    }
}
