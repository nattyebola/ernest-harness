<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\Figure;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a figure the browser can draw (a ```svg block read as SVG: App\Markdown\Block\FigureBlock).
 * Whether the drawing is right (two lines really parallel) is only seen by a person.
 */
#[AsTaggedItem('answer_figure')]
final readonly class AnswerFigure implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(array_any(
            $this->segments->of($trial->lastTurn()->answer),
            static fn (TextSegment $segment): bool => $segment->block instanceof Figure && $segment->block->drawable(),
        ));
    }
}
