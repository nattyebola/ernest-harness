<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\TextSegments;
use App\Scene\SceneRequest;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a 3D scene that moves (a readable ```scene block with a formula of t, a spin, an orbit
 * with a period or a brief object: SceneRequest::$animated). Whether it moves as it should is only seen by a person.
 */
#[AsTaggedItem('answer_moving_scene')]
final readonly class AnswerMovingScene implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $scenes = AnswerScene::scenes($this->segments, $trial);
        $moving = \count(array_filter($scenes, static fn (SceneRequest $scene): bool => $scene->animated));

        return CheckResult::of($moving > 0, \sprintf('%d scene(s), %d moving', \count($scenes), $moving));
    }
}
