<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * A scenario ready to run: its title and its steps, background included, outline values substituted.
 */
final readonly class EvalScenario
{
    /**
     * @param list<EvalStepCall> $steps
     */
    public function __construct(
        public string $title,
        public array $steps,
    ) {
    }
}
