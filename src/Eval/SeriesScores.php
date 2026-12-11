<?php

declare(strict_types=1);

namespace App\Eval;

use App\Entity\EvalSeries;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;

/**
 * Global scores of finished series (SeriesScore), for the pages "Evals", "OpenRouter" and "Models". A series cancelled
 * or stopped (cost cap, rate limit) gets none: its scenarios ran unevenly.
 */
final readonly class SeriesScores
{
    public function __construct(
        private EvalTrialRepository $trials,
        private EvalSeriesRepository $series,
    ) {
    }

    /**
     * @param list<EvalSeries> $series
     *
     * @return array<string, SeriesScore> by label, finished series only
     */
    public function of(array $series): array
    {
        $done = array_values(array_filter($series, static fn (EvalSeries $one): bool => EvalSeries::DONE === $one->getStatus()));
        $data = $this->trials->scoreDataOf(array_map(static fn (EvalSeries $one): string => $one->getLabel(), $done));
        $scores = [];
        foreach ($done as $one) {
            $scenarios = $data[$one->getLabel()]['scenarios'] ?? [];
            $trials = array_sum(array_column($scenarios, 'trials'));
            if (0 === $trials) {
                continue;
            }
            $scores[$one->getLabel()] = new SeriesScore(
                array_sum(array_map(static fn (array $scenario): float => $scenario['passed'] / $scenario['trials'], $scenarios)) / \count($scenarios),
                $trials,
                ($data[$one->getLabel()]['cost'] ?? 0.0) / $trials,
                $one->getFiles(),
                \count($scenarios),
            );
        }

        return $scores;
    }

    /**
     * The latest finished series of each model, with its score.
     *
     * @return array<string, array{series: EvalSeries, score: SeriesScore}> model name => latest scored series
     */
    public function latestPerModel(): array
    {
        $latest = $this->series->latestDonePerModel();
        $scores = $this->of(array_values($latest));
        $result = [];
        foreach ($latest as $model => $series) {
            if (isset($scores[$series->getLabel()])) {
                $result[$model] = ['series' => $series, 'score' => $scores[$series->getLabel()]];
            }
        }

        return $result;
    }
}
