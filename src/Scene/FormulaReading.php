<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * A readable formula (Formula::read()): whether it changes with the time, so the scene moves, and its value if
 * it does not (NAN or INF where the browser would compute no number: 1/0, sqrt(-1)).
 */
final readonly class FormulaReading
{
    public function __construct(
        public bool $dependsOnTime,
        public ?float $value,
    ) {
    }
}
