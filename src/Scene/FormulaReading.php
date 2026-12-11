<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * A readable formula (Formula::read()): whether it changes with the time, so the scene moves.
 */
final readonly class FormulaReading
{
    public function __construct(
        public bool $dependsOnTime,
    ) {
    }
}
