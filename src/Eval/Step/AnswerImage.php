<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\Block\ImageView;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer holds a readable ```image block (a subject or a file: App\Markdown\Block\ImageBlock). The
 * detail names what it shows. Whether Wikipedia has a photo of the subject is not checked: evals never call Wikimedia
 * (only the chat's worker does, at the end of a turn).
 */
#[AsTaggedItem('answer_image')]
final readonly class AnswerImage implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $images = array_values(array_filter(
            array_map(static fn (TextSegment $segment): ?ImageView => $segment->block instanceof ImageView ? $segment->block : null, $this->segments->of($trial->lastTurn()->answer)),
            static fn (?ImageView $image): bool => $image instanceof ImageView && $image->readable(),
        ));
        if ([] === $images) {
            return CheckResult::of(false, 'no readable image');
        }

        return CheckResult::of(true, implode(', ', array_map(static fn (ImageView $image): string => $image->subject ?? 'file: '.$image->file, $images)));
    }
}
