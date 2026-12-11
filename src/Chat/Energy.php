<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFilter;

/**
 * What model calls cost in energy, shown as minutes of an oven turned on (to remind everyone that a model costs
 * money AND energy). An estimate, not a measure: no provider publishes its
 * consumption; the rate and the oven are configuration (app.energy, with their sources).
 */
final readonly class Energy
{
    /**
     * @param array{wh_per_thousand_tokens: float, oven_watts: float} $energy
     */
    public function __construct(
        #[Autowire(param: 'app.energy')]
        private array $energy,
    ) {
    }

    /**
     * Watt-hours of this many tokens (sent and received, cached included: one rate for all).
     */
    public function wattHours(int $tokens): float
    {
        return $tokens / 1000 * $this->energy['wh_per_thousand_tokens'];
    }

    /**
     * Minutes the reference oven would stay on with the same energy.
     */
    #[AsTwigFilter('oven_minutes')]
    public function ovenMinutes(int $tokens): float
    {
        return $this->wattHours($tokens) / $this->energy['oven_watts'] * 60;
    }
}
