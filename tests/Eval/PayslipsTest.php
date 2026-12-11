<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\Step\Payslips;
use App\Tests\Isolation\TestFiles;
use PHPUnit\Framework\TestCase;

/**
 * The generator moved from evals/bulletins/generer.php (deleted) to an eval step: the same seed must keep giving the
 * same files and the same expected total, or the series before and after are no longer comparable. The fixture and
 * the total were produced by generer.php with seed 3, before it was deleted.
 */
final class PayslipsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TestFiles::directory().'/payslips';
    }

    public function testGeneratesTheSameDataAsTheFormerScript(): void
    {
        [$annual, $monthly] = Payslips::generate($this->directory, 3);

        self::assertSame('43686.64', \sprintf('%.2f', $annual));
        self::assertCount(10, $monthly);
        self::assertSame(4183.38, $monthly['2026-03'], 'A month with a bonus.');
        self::assertFileEquals(__DIR__.'/fixtures/payslip-seed3-2026-03.txt', $this->directory.'/2026-03.txt');
    }
}
