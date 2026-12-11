<?php

declare(strict_types=1);

namespace App\Command;

use App\Eval\SeriesComparison;
use App\Repository\EvalTrialRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Two eval series side by side, per scenario: rates, 95 % intervals and whether they overlap (an overlap means the
 * difference is not measured), with the turns' averages. Before keeping a change, read the transcripts too.
 */
#[AsCommand(name: 'eval:compare', description: 'Compares two eval series (labels of eval:run), scenario by scenario')]
final readonly class EvalCompareCommand
{
    public function __construct(
        private SeriesComparison $comparison,
        private EvalTrialRepository $trials,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Label of the first series (the reference)')] string $before,
        #[Argument(description: 'Label of the second series (the variant)')] string $after,
    ): int {
        foreach ([$before, $after] as $label) {
            if (0 === $this->trials->count(['label' => $label])) {
                $io->error(\sprintf('No series "%s".', $label));

                return Command::FAILURE;
            }
        }

        $rows = [];
        foreach ($this->comparison->compare($before, $after) as $row) {
            $verdict = match ($row['different']) {
                null => '—',
                true => 'different',
                false => 'overlap: not measured',
            };
            $rows[] = [$row['scenario'], $this->rate($row['before']), $this->rate($row['after']), $verdict, $this->averages($row['before']), $this->averages($row['after'])];
        }
        $io->table(['Scenario', $before, $after, '95 % intervals', 'Tool calls · s ('.$before.')', 'Tool calls · s ('.$after.')'], $rows);

        return Command::SUCCESS;
    }

    /**
     * @param array{ok: int, trials: int, extra: int, low: float, high: float}|null $row
     */
    private function rate(?array $row): string
    {
        return null === $row ? '—' : \sprintf('%d/%d (%.0f–%.0f %%)%s', $row['ok'], $row['trials'], $row['low'], $row['high'], $row['extra'] > 0 ? ', '.$row['extra'].' extra' : '');
    }

    /**
     * @param array{toolCalls: float, seconds: float}|null $row
     */
    private function averages(?array $row): string
    {
        return null === $row ? '—' : \sprintf('%.1f · %.1f', $row['toolCalls'], $row['seconds']);
    }
}
