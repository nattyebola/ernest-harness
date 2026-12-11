<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Why a ```map block is unreadable, and the line at fault (null when the whole block is: too long, too many points…).
 */
final readonly class MapProblem
{
    public function __construct(
        public MapFault $fault,
        public ?string $line = null,
    ) {
    }
}
