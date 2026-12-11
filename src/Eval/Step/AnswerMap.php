<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\MapView;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a map whose places were all found (a readable ```map block, nothing listed as not found
 * under it: App\Markdown\Block\MapBlock). The detail counts the places not found. Whether a place stands where it
 * should is only seen by a person.
 */
#[AsTaggedItem('answer_map')]
final readonly class AnswerMap implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $maps = array_values(array_filter(
            array_map(static fn (TextSegment $segment): ?MapView => $segment->block instanceof MapView ? $segment->block : null, $this->segments->of($trial->lastTurn()->answer)),
            static fn (?MapView $map): bool => $map instanceof MapView && $map->drawable(),
        ));
        if ([] === $maps) {
            return CheckResult::of(false, 'no readable map');
        }
        $missing = array_sum(array_map(static fn (MapView $map): int => \count($map->missing), $maps));

        return CheckResult::of(0 === $missing, \sprintf('%d map(s), %d place(s) not found', \count($maps), $missing));
    }
}
