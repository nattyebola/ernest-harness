<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: no turn of the trial made more tool calls than a limit (retries included).
 */
#[AsTaggedItem('at_most_tool_calls')]
final readonly class AtMostToolCalls implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $calls = array_sum(array_map(static fn (\App\Chat\TurnResult $turn): int => $turn->toolCalls, $trial->turns()));

        return CheckResult::of($calls <= (int) $arguments['count'], $calls.' calls');
    }
}
