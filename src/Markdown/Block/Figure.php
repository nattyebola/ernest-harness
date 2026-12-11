<?php

declare(strict_types=1);

namespace App\Markdown\Block;

/**
 * A ```svg block as the page shows it (FigureBlock): an image and its text alternative, or no image when the browser
 * could not draw it (its code is then shown under a note).
 */
final readonly class Figure
{
    /**
     * @param string|null $src   the SVG as a data URI, null when the block is no SVG a browser would draw
     * @param string|null $title its <title>, if the model gave one
     */
    public function __construct(
        public ?string $src = null,
        public ?string $title = null,
    ) {
    }

    public function drawable(): bool
    {
        return null !== $this->src;
    }
}
