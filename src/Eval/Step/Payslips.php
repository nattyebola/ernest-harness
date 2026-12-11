<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Setup: 10 synthetic monthly payslips of 2026 in "pdftotext -layout" style, amounts like "3 495.62" (space as thousands
 * separator, the $NF trap of real payslip layouts), seeded by the trial's number: same data for the same seed.
 * Remembers the expected figures for AnnualGross and MonthlyCsv.
 *
 * The payslip lines are French on purpose: they are the document's content (data), not text of the harness.
 */
#[AsTaggedItem('payslips')]
final readonly class Payslips implements EvalStep
{
    public const string ANNUAL = 'payslips.annual';
    public const string MONTHLY = 'payslips.monthly';

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $directory = $trial->path($arguments['directory']);
        [$annual, $monthly] = self::generate($directory, $trial->number);
        $trial->remember(self::ANNUAL, $annual);
        $trial->remember(self::MONTHLY, $monthly);

        return null;
    }

    /**
     * @return array{float, array<string, float>} the extrapolated annual gross, and each month's gross ("2026-01" => …)
     */
    public static function generate(string $directory, int $seed): array
    {
        mt_srand($seed);
        $filesystem = new Filesystem();
        $format = static fn (float $value): string => number_format($value, 2, '.', ' ');
        $base = mt_rand(280000, 420000) / 100;
        $cumulative = 0.0;
        $monthly = [];
        for ($month = 1; $month <= 10; ++$month) {
            $bonus = \in_array($month, [3, 7], true) ? mt_rand(30000, 90000) / 100 : 0.0;
            $seniority = round($base * 0.03, 2);
            $gross = round($base + $seniority + $bonus, 2);
            $cumulative += $gross;
            $social = round($gross * 0.069, 2);
            $net = round($gross * 0.78, 2);
            $lines = [
                \sprintf('%-60s%s', 'EXEMPLE SAS', 'BULLETIN DE SALAIRE'),
                \sprintf('%-60s%s', '12 avenue des Tests', \sprintf('Période du 01/%02d/2026 au 28/%02d/2026', $month, $month)),
                '',
                \sprintf('%-40s%15s%15s%20s', 'Désignation', 'Base', 'Taux', 'Montant'),
                \sprintf('%-40s%15s%15s%20s', 'Salaire de base', '151.67', $format($base / 151.67), $format($base)),
                \sprintf('%-40s%15s%15s%20s', 'Prime d\'ancienneté', $format($base), '3.00', $format($seniority)),
            ];
            if ($bonus > 0) {
                $lines[] = \sprintf('%-40s%15s%15s%20s', 'Prime exceptionnelle', '', '', $format($bonus));
            }
            $lines[] = \sprintf('%-40s%15s%15s%20s', 'Salaire brut', '', '', $format($gross));
            $lines[] = \sprintf('%-40s%15s%15s%20s', 'Sécurité sociale plafonnée', $format($gross), '6.900', $format($social));
            $lines[] = \sprintf('%-40s%15s%15s%20s', 'Net à payer avant impôt', '', '', $format($net));
            $lines[] = '';
            $lines[] = \sprintf('%-10s%12s%16s%16s%16s', '', 'Heures', 'Brut', 'Net imposable', 'Total versé');
            $lines[] = \sprintf('%-10s%12s%16s%16s%16s', 'Mois', '151.67', $format($gross), $format($net * 1.05), $format($net));
            $lines[] = \sprintf('%-10s%12s%16s%16s%16s', 'Année', $format(151.67 * $month), $format($cumulative), $format($cumulative * 0.82), $format($cumulative * 0.78));
            $filesystem->dumpFile(\sprintf('%s/2026-%02d.txt', $directory, $month), implode("\n", $lines)."\n");
            $monthly[\sprintf('2026-%02d', $month)] = $gross;
        }

        return [round(array_sum($monthly) / 10 * 12, 2), $monthly];
    }
}
