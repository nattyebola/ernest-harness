<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Map\LegendEntry;

/**
 * A ```map block as the page shows it (MapBlock): the map as an image, its title, its legend and the places the atlas
 * did not find; or no image when the block is unreadable (its code is then shown under a note).
 */
final readonly class MapView
{
    /**
     * @param string|null       $src     the SVG as a data URI, null when the block is unreadable
     * @param list<LegendEntry> $legend
     * @param list<string>      $missing places named in the block that the atlas does not know
     */
    public function __construct(
        public ?string $src = null,
        public int $width = 0,
        public int $height = 0,
        public ?string $title = null,
        public array $legend = [],
        public array $missing = [],
    ) {
    }

    public function drawable(): bool
    {
        return null !== $this->src;
    }
}
