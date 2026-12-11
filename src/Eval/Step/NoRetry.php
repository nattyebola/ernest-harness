<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the harness's guards retried no turn of the trial (empty answer, amounts computed in the head).
 */
#[AsTaggedItem('no_retry')]
final readonly class NoRetry implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $retries = array_merge(...array_map(static fn (\App\Chat\TurnResult $turn): array => array_map(static fn (\App\Chat\TurnRetry $retry): string => $retry->guard, $turn->retries), $trial->turns()));

        return CheckResult::of([] === $retries, implode(', ', $retries));
    }
}
