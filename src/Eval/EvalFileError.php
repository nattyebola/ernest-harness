<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * An eval file that cannot run: syntax error, unknown phrase, no scenario.
 */
final class EvalFileError extends \RuntimeException
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        public readonly string $path,
        public readonly array $errors,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($path.': '.implode("\n", $errors), 0, $previous);
    }
}
