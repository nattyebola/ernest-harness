<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer contains a text (case and spacing ignored).
 */
#[AsTaggedItem('answer_contains')]
final readonly class AnswerContains implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        return CheckResult::of(self::contains($trial->lastTurn()->answer, $arguments['text']));
    }

    public static function contains(string $haystack, string $needle): bool
    {
        $normalize = static fn (string $text): string => mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return str_contains($normalize($haystack), $normalize(trim($needle)));
    }
}
