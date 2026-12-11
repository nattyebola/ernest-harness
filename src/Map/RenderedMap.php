<?php

declare(strict_types=1);

namespace App\Map;

/**
 * A ```map block drawn: the SVG, its legend, and the places the atlas did not find (named under the map, so that a
 * missing marker is seen).
 */
final readonly class RenderedMap
{
    /**
     * @param list<LegendEntry> $legend
     * @param list<string>      $missing
     */
    public function __construct(
        public string $svg,
        public int $height,
        public ?string $title,
        public array $legend,
        public array $missing,
    ) {
    }
}
