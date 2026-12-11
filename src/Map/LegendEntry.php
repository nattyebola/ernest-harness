<?php

declare(strict_types=1);

namespace App\Map;

/**
 * One line of a map's legend, under the image: a numbered point, or the colour of a line, an arrow, an area or
 * highlighted places, with the words the model wrote.
 */
final readonly class LegendEntry
{
    public function __construct(
        public AnnotationKind $kind,
        public string $label,
        public ?string $note = null,
        public ?int $number = null,
        public ?string $color = null,
    ) {
    }
}
