<?php

declare(strict_types=1);

namespace App\Map;

/**
 * The keys of a ```map block that draw something (MapRequest).
 */
enum AnnotationKind: string
{
    /** A numbered marker, named in the legend. */
    case Point = 'point';
    /** A route through places, in order. */
    case Line = 'line';
    /** A line ending in an arrowhead: a journey, a migration. */
    case Arrow = 'arrow';
    /** A shape drawn by its corners. */
    case Area = 'area';
    /** Countries, regions, seas, ranges, rivers… coloured. */
    case Highlight = 'highlight';

    public function minPlaces(): int
    {
        return match ($this) {
            self::Line, self::Arrow => 2,
            self::Area => 3,
            default => 1,
        };
    }
}
