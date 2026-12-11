<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What a dollar of OpenRouter list price really costs (app.openrouter.billing).
 *
 * OpenRouter adds nothing per token: its fee is taken on each credit top-up (a rate, with a minimum per top-up),
 * then VAT applies to credits and fee. Example: 10 $ of credits paid 12.96 $
 * (10 + 0.80 minimum fee, × 1.20 VAT). The API does not give these figures: they are configuration.
 */
final readonly class OpenRouterBilling
{
    /**
     * @param array{fee_rate: float, fee_minimum: float, vat_rate: float, top_up: float} $billing
     */
    public function __construct(
        #[Autowire(param: 'app.openrouter.billing')]
        private array $billing,
    ) {
    }

    /**
     * Fee actually paid on the usual top-up, as a rate: the minimum weighs on small top-ups.
     */
    public function feeRate(): float
    {
        return max($this->billing['fee_rate'], $this->billing['fee_minimum'] / $this->billing['top_up']);
    }

    public function vatRate(): float
    {
        return $this->billing['vat_rate'];
    }

    public function topUp(): float
    {
        return $this->billing['top_up'];
    }

    /**
     * Real cost of one dollar of list price.
     */
    public function multiplier(): float
    {
        return (1 + $this->feeRate()) * (1 + $this->vatRate());
    }

    public function real(float $listPrice): float
    {
        return $listPrice * $this->multiplier();
    }
}
