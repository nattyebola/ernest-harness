<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Repository\TurnMetricsRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The turns the admin page "OpenRouter" compares models with, from turn_metrics over the
 * last 30 days, answered turns of OpenRouter models only (a local model's long answers would weigh on every price):
 *
 * - the typical turn: their average input, cached share, output and model calls; app.turn_profile while fewer than
 *   MIN_TURNS such turns exist;
 * - a model with MIN_MODEL_TURNS turns of its own keeps the typical turn's tokens (models stay comparable) but takes
 *   its own cached share (a provider caches or not: Anthropic only when asked) and its own measured duration.
 */
final readonly class TurnProfiles
{
    public const int DAYS = 30;
    public const int MIN_TURNS = 50;
    public const int MIN_MODEL_TURNS = 20;

    /**
     * @param array{input_tokens: int, cached_share: float, output_tokens: int, model_calls: float} $default
     */
    public function __construct(
        private TurnMetricsRepository $metrics,
        private ClockInterface $clock,
        #[Autowire(param: 'app.turn_profile')]
        private array $default,
    ) {
    }

    /**
     * @param list<string> $catalogue ids of the OpenRouter catalogue: only their turns are counted
     *
     * @return array{typical: TurnProfile, measured: bool, models: array<string, TurnProfile>} measured: the typical
     *                                                                                         turn comes from turn_metrics
     */
    public function read(array $catalogue): array
    {
        $totals = array_intersect_key(
            $this->metrics->answeredTotalsPerModel($this->clock->now()->modify(\sprintf('-%d days', self::DAYS))),
            array_flip($catalogue),
        );

        $sum = ['turns' => 0, 'input' => 0, 'cached' => 0, 'output' => 0, 'calls' => 0];
        foreach ($totals as $total) {
            foreach (array_keys($sum) as $key) {
                $sum[$key] += $total[$key];
            }
        }
        $measured = $sum['turns'] >= self::MIN_TURNS && $sum['input'] > 0;
        $typical = $measured
            ? new TurnProfile(
                (int) round($sum['input'] / $sum['turns']),
                $sum['cached'] / $sum['input'],
                (int) round($sum['output'] / $sum['turns']),
                $sum['calls'] / $sum['turns'],
            )
            : new TurnProfile($this->default['input_tokens'], $this->default['cached_share'], $this->default['output_tokens'], $this->default['model_calls']);

        $models = [];
        foreach ($totals as $model => $total) {
            if ($total['turns'] >= self::MIN_MODEL_TURNS && $total['input'] > 0) {
                $models[$model] = new TurnProfile(
                    $typical->inputTokens,
                    $total['cached'] / $total['input'],
                    $typical->outputTokens,
                    $typical->modelCalls,
                    $total['ms'] / $total['turns'] / 1000,
                );
            }
        }

        return ['typical' => $typical, 'measured' => $measured, 'models' => $models];
    }
}
