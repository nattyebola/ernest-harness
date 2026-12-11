<?php

declare(strict_types=1);

namespace App\Eval;

use App\OpenRouter\OpenRouterModel;
use App\OpenRouter\OpenRouterModelList;
use App\Repository\EvalTrialRepository;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * What one trial of an eval file should cost on a paid model, before queuing a series: the average of its past trials
 * on that model if any, otherwise its average tokens on any model at this model's list price. Null: no idea yet.
 */
final readonly class EvalEstimator
{
    public function __construct(
        private EvalTrialRepository $trials,
        private OpenRouterModelList $models,
    ) {
    }

    public function perTrial(string $file, string $model): ?float
    {
        $past = $this->trials->averageCost($file, $model);
        if (null !== $past) {
            return $past;
        }
        $tokens = $this->trials->averageTokens($file);
        $pricing = $this->pricing($model);
        if (null === $tokens || !$pricing instanceof OpenRouterModel || $pricing->pricing->isVariable()) {
            return null;
        }

        return ($tokens['prompt'] * $pricing->pricing->promptPerMillion() + $tokens['completion'] * $pricing->pricing->completionPerMillion()) / 1_000_000;
    }

    private function pricing(string $model): ?OpenRouterModel
    {
        try {
            return $this->models->all()[$model] ?? null;
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
