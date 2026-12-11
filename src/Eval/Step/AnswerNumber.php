<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\Amounts;
use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer gives a number, written any way a model writes it ("1 234,5", "1234.50").
 */
#[AsTaggedItem('answer_number')]
final readonly class AnswerNumber implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $expected = Amounts::in($arguments['number'])[0] ?? throw new \InvalidArgumentException(\sprintf('"%s" is not a number.', $arguments['number']));
        $found = array_filter(Amounts::in($trial->lastTurn()->answer), static fn (float $value): bool => abs($value - $expected) < 0.005);

        return CheckResult::of([] !== $found);
    }
}
