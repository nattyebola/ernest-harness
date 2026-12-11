<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: none of the agent's commands contains a text (e.g. "pip install": the jail has no network, what is installed
 * is all there is).
 */
#[AsTaggedItem('no_command_containing')]
final readonly class NoCommandContaining implements EvalStep
{
    public function __construct(
        private Commands $commands,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        $commands = $this->commands->of($trial);
        $matching = array_filter($commands, static fn (string $command): bool => str_contains($command, $arguments['text']));

        return CheckResult::of([] === $matching, \sprintf('%d of %d commands', \count($matching), \count($commands)));
    }
}
