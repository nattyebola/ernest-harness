<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the agent ran no command (the answer was in the context: the date, the question itself).
 */
#[AsTaggedItem('no_command')]
final readonly class NoCommand implements EvalStep
{
    public function __construct(
        private Commands $commands,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $count = \count($this->commands->of($trial));

        return CheckResult::of(0 === $count, $count.' commands');
    }
}
