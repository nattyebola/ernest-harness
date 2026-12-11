<?php

declare(strict_types=1);

namespace App\Map;

/**
 * One line of a ```map block that draws something: a point, a line, an arrow, an area or highlighted places.
 */
final readonly class Annotation
{
    /**
     * @param non-empty-list<PlaceRef> $places
     */
    public function __construct(
        public AnnotationKind $kind,
        public array $places,
        public ?string $label = null,
    ) {
    }
}
