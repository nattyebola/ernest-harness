<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Markdown\TextSegments;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the last answer asks at least {count} questions the page shows as a form (```choices blocks it can read:
 * App\Markdown\Block\Choices).
 */
#[AsTaggedItem('answer_questions')]
final readonly class AnswerQuestions implements EvalStep
{
    public function __construct(private TextSegments $segments)
    {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $expected = filter_var($arguments['count'], \FILTER_VALIDATE_INT) ?: throw new \InvalidArgumentException(\sprintf('"%s" is not a count.', $arguments['count']));

        return CheckResult::of(\count($this->segments->questions($trial->lastTurn()->answer)) >= $expected);
    }
}
