<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the agent never ran the same command twice (an action redone after it succeeded, seen on qwen3).
 */
#[AsTaggedItem('no_repeated_command')]
final readonly class NoRepeatedCommand implements EvalStep
{
    public function __construct(
        private Commands $commands,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $commands = array_map(trim(...), $this->commands->of($trial));
        $repeated = array_keys(array_filter(array_count_values($commands), static fn (int $count): bool => $count > 1));

        return CheckResult::of([] === $repeated, [] === $repeated ? '' : \count($repeated).' repeated');
    }
}
