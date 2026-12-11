<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\DiagramBlock;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a diagram (a Mermaid block, drawn by the page: App\Markdown\Block\DiagramBlock). Whether Mermaid
 * can read it is only known in the browser.
 */
#[AsTaggedItem('answer_diagram')]
final readonly class AnswerDiagram implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(AnswerBlocks::holds($trial->lastTurn()->answer, DiagramBlock::LANGUAGE));
    }
}
