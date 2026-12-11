<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\Step\MonthlyCsv;
use App\Eval\Verdict;
use PHPUnit\Framework\TestCase;

/**
 * The rules of the monthly CSV check of the payslip evals, on the cases they were written for.
 */
final class MonthlyCsvTest extends TestCase
{
    private const array EXPECTED = ['2026-01' => 3495.62, '2026-02' => 4211.07];

    public function testEveryMonthWithItsExactAmountIsRight(): void
    {
        $result = MonthlyCsv::score("mois;brut\n2026-01;3495.62\n2026-02;4211.07\n", self::EXPECTED);

        self::assertSame(Verdict::Ok, $result->verdict, 'A header line is tolerated.');
        self::assertSame('2/2 months, 0 unknown, 0 malformed or duplicate', $result->detail);
    }

    public function testCommasAndSpacesAreAccepted(): void
    {
        self::assertSame(Verdict::Ok, MonthlyCsv::score("2026-01,3 495,62\n2026-02;4211,07", self::EXPECTED)->verdict);
    }

    public function testAWrongMissingOrMalformedLineIsWrong(): void
    {
        self::assertSame(Verdict::Wrong, MonthlyCsv::score("2026-01;3495.60\n2026-02;4211.07", self::EXPECTED)->verdict, 'One cent off.');
        self::assertSame(Verdict::Wrong, MonthlyCsv::score('2026-01;3495.62', self::EXPECTED)->verdict, 'A month missing.');
        self::assertSame(Verdict::Wrong, MonthlyCsv::score("2026-01;3495.62\n2026-02;4211.07\n2026-02;4211.07", self::EXPECTED)->verdict, 'A duplicate.');
        self::assertSame(Verdict::Wrong, MonthlyCsv::score("2026-01;3495.62\n2026-02;4211.07\n02/2026 4211.07", self::EXPECTED)->verdict, 'Another format.');
        self::assertSame(Verdict::Wrong, MonthlyCsv::score("2026-01;3495.62\n2026-02;4211.07\n2026-11;1.00", self::EXPECTED)->verdict, 'An unknown month.');
    }
}
