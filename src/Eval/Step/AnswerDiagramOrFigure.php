<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Eval\Verdict;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer shows a drawing, a Mermaid diagram or a ```svg figure (evals/documents.feature: five marks
 * drawn in SVG are a chart as much as in Mermaid).
 */
#[AsTaggedItem('answer_diagram_or_figure')]
final readonly class AnswerDiagramOrFigure implements EvalStep
{
    public function __construct(
        private AnswerDiagram $diagram,
        private AnswerFigure $figure,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return match (true) {
            Verdict::Ok === $this->diagram->run($trial, [], null)->verdict => CheckResult::of(true, 'diagram'),
            Verdict::Ok === $this->figure->run($trial, [], null)->verdict => CheckResult::of(true, 'figure'),
            default => CheckResult::of(false),
        };
    }
}
