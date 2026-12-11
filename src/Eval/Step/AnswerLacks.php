<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer does not contain a text (case and spacing ignored).
 */
#[AsTaggedItem('answer_lacks')]
final readonly class AnswerLacks implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(!AnswerContains::contains($trial->lastTurn()->answer, $arguments['text']));
    }
}
