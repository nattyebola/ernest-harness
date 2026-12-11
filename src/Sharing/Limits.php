<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Entity\SharingSetting;

/**
 * The sharing limits in force: the admin's (setting) or the app.sharing defaults (setting null).
 */
final readonly class Limits
{
    public function __construct(
        public int $monthlyTokens,
        public int $turnTokens,
        public float $monthlyDollars,
        public ?SharingSetting $setting,
    ) {
    }
}
