<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * Why a ```scene block is unreadable, and the line at fault (null when the whole block is: too long, too many objects…).
 */
final readonly class SceneProblem
{
    public function __construct(
        public SceneFault $fault,
        public ?string $line = null,
    ) {
    }
}
