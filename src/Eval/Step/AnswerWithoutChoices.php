<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\ChoicesBlock;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer offers no choices (no ```choices block at all, even one the page could not read).
 */
#[AsTaggedItem('answer_without_choices')]
final readonly class AnswerWithoutChoices implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(!AnswerBlocks::holds($trial->lastTurn()->answer, ChoicesBlock::LANGUAGE));
    }
}
