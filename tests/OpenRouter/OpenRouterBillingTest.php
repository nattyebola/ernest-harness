<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterBilling;
use PHPUnit\Framework\TestCase;

final class OpenRouterBillingTest extends TestCase
{
    public function testTheRealCaseOfATenDollarTopUp(): void
    {
        // A real purchase: 10 $ of credits cost 12.96 $ (0.80 $ minimum fee, then 20 % VAT on 10.80 $).
        $billing = new OpenRouterBilling(['fee_rate' => 0.055, 'fee_minimum' => 0.80, 'vat_rate' => 0.20, 'top_up' => 10.0]);

        self::assertEqualsWithDelta(0.08, $billing->feeRate(), 1e-9, 'The minimum weighs on a small top-up.');
        self::assertEqualsWithDelta(12.96, $billing->real(10.0), 1e-9);
    }

    public function testTheFeeRateAppliesAboveTheMinimum(): void
    {
        $billing = new OpenRouterBilling(['fee_rate' => 0.055, 'fee_minimum' => 0.80, 'vat_rate' => 0.20, 'top_up' => 50.0]);

        self::assertEqualsWithDelta(0.055, $billing->feeRate(), 1e-9);
        self::assertEqualsWithDelta(1.266, $billing->multiplier(), 1e-9);
    }
}
