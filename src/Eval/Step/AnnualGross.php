<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\Amounts;
use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check (payslips): the last answer gives the extrapolated annual gross of the generated payslips, within a tolerance
 * in euros; EXTRA (passed, a tag) when another annual-scale amount stands next to it (`Amounts::check()`).
 */
#[AsTaggedItem('annual_gross')]
final readonly class AnnualGross implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $expected = $trial->recall(Payslips::ANNUAL);
        \assert(\is_float($expected));

        return Amounts::check($trial->lastTurn()->answer, $expected, (float) str_replace(',', '.', $arguments['tolerance']));
    }
}
