<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\SceneView;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use App\Scene\SceneRequest;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a 3D scene the page can draw (a readable ```scene block: App\Markdown\Block\SceneBlock).
 * Whether it looks like what it shows is only seen by a person.
 */
#[AsTaggedItem('answer_scene')]
final readonly class AnswerScene implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $scenes = self::scenes($this->segments, $trial);

        return CheckResult::of([] !== $scenes, \sprintf('%d scene(s)', \count($scenes)));
    }

    /** @return list<SceneRequest> the readable scenes of the last answer */
    public static function scenes(TextSegments $segments, Trial $trial): array
    {
        return array_values(array_filter(array_map(
            static fn (TextSegment $segment): ?SceneRequest => $segment->block instanceof SceneView ? $segment->block->scene : null,
            $segments->of($trial->lastTurn()->answer),
        )));
    }
}
