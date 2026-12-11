<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * A step of a scenario, matched to the phrase of an EvalStep when the file is loaded.
 */
final readonly class EvalStepCall
{
    /**
     * @param array<string, string> $arguments
     */
    public function __construct(
        public string $key,
        public array $arguments,
        public ?string $text,
        // As written in the file, keyword included ("Alors la réponse contient …"): what the report shows.
        public string $phrase,
        public int $line,
    ) {
    }
}
