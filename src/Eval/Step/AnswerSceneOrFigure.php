<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Eval\Verdict;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer shows a 3D scene or a ```svg figure (evals/scenes.feature: a flat
 * figure of a water molecule, its angle drawn, answers the question as well as a scene).
 */
#[AsTaggedItem('answer_scene_or_figure')]
final readonly class AnswerSceneOrFigure implements EvalStep
{
    public function __construct(
        private AnswerScene $scene,
        private AnswerFigure $figure,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return match (true) {
            Verdict::Ok === $this->scene->run($trial, [], null)->verdict => CheckResult::of(true, 'scene'),
            Verdict::Ok === $this->figure->run($trial, [], null)->verdict => CheckResult::of(true, 'figure'),
            default => CheckResult::of(false),
        };
    }
}
