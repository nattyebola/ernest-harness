<?php

declare(strict_types=1);

namespace App\Eval;

use App\Repository\EvalTrialRepository;

/**
 * Two series side by side, per scenario (eval:compare and the admin page): rates, 95 % intervals, and whether the
 * difference is measured (the intervals do not overlap) or not.
 */
final readonly class SeriesComparison
{
    public function __construct(
        private EvalTrialRepository $trials,
    ) {
    }

    /**
     * @return list<array{scenario: string, before: array{ok: int, trials: int, extra: int, low: float, high: float, toolCalls: float, seconds: float, cost: float|null}|null, after: array{ok: int, trials: int, extra: int, low: float, high: float, toolCalls: float, seconds: float, cost: float|null}|null, different: bool|null}>
     */
    public function compare(string $before, string $after): array
    {
        $series = [];
        foreach (['before' => $before, 'after' => $after] as $side => $label) {
            foreach ($this->trials->summary($label) as $row) {
                [$low, $high] = Wilson::interval($row['ok'], $row['trials']);
                $series[$side][$row['scenario']] = ['ok' => $row['ok'], 'trials' => $row['trials'], 'extra' => $row['extra'], 'low' => $low, 'high' => $high, 'toolCalls' => $row['toolCalls'], 'seconds' => $row['seconds'], 'cost' => $row['cost']];
            }
        }

        $rows = [];
        foreach (array_unique([...array_keys($series['before'] ?? []), ...array_keys($series['after'] ?? [])]) as $scenario) {
            $a = $series['before'][$scenario] ?? null;
            $b = $series['after'][$scenario] ?? null;
            $rows[] = [
                'scenario' => (string) $scenario,
                'before' => $a,
                'after' => $b,
                'different' => null === $a || null === $b ? null : ($a['high'] < $b['low'] || $b['high'] < $a['low']),
            ];
        }

        return $rows;
    }
}
