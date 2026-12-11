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
 * Check: the last answer holds no diagram (no Mermaid block: App\Markdown\Block\DiagramBlock).
 */
#[AsTaggedItem('answer_without_diagram')]
final readonly class AnswerWithoutDiagram implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(!AnswerBlocks::holds($trial->lastTurn()->answer, DiagramBlock::LANGUAGE));
    }
}
