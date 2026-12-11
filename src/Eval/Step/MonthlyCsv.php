<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Check (payslips): the agent wrote a CSV with one "2026-MM;amount" line per month, each with the exact gross of the
 * generated payslip (to the cent). A header line is tolerated, "," as separator too; a missing, extra, duplicate or
 * malformed data line is WRONG.
 */
#[AsTaggedItem('monthly_csv')]
final readonly class MonthlyCsv implements EvalStep
{
    public function __construct(
        private Filesystem $filesystem,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $expected = $trial->recall(Payslips::MONTHLY);
        \assert(\is_array($expected));
        try {
            $csv = $this->filesystem->readFile($trial->path($arguments['path']));
        } catch (IOException) {
            return CheckResult::of(false, 'missing');
        }

        return self::score($csv, $expected);
    }

    /**
     * @param array<mixed> $expected month ("2026-01") => gross
     */
    public static function score(string $csv, array $expected): CheckResult
    {
        $found = [];
        $extra = 0;
        foreach (preg_split('/\R/u', $csv) ?: [] as $line) {
            if (1 === preg_match('/^\s*(2026-\d{2})\s*[;,]\s*([\d ]+(?:[.,]\d{1,2})?)\s*$/u', $line, $match)) {
                $extra += isset($found[$match[1]]) ? 1 : 0;
                $found[$match[1]] = round((float) str_replace([' ', ','], ['', '.'], $match[2]), 2);
            } elseif (1 === preg_match('/\d/', $line) && 1 !== preg_match('/^\s*[A-Za-zé]/u', $line)) {
                // A data line in another format.
                ++$extra;
            }
        }
        $right = \count(array_filter($expected, static fn (mixed $amount, int|string $month): bool => isset($found[$month]) && \is_float($amount) && abs($found[$month] - $amount) < 0.005, \ARRAY_FILTER_USE_BOTH));
        $unknown = \count(array_diff_key($found, $expected));

        return CheckResult::of($right === \count($expected) && 0 === $unknown && 0 === $extra, \sprintf('%d/%d months, %d unknown, %d malformed or duplicate', $right, \count($expected), $unknown, $extra));
    }
}
