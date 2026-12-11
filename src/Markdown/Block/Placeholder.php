<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The room a block keeps while it is written, and until the browser draws it: a Bootstrap skeleton
 * (chat/_pending_block.html.twig) about as tall as what will be shown, so the bubble grows once, when the block is
 * shown, instead of at every line of its code.
 *
 * The height is an estimate (a diagram's depends on its nodes): a shape of the given width-to-height ratio, as wide as
 * the bubble up to maxWidth, then lines under it (a legend, a credit) or alone (a formula, answers to choose).
 */
final readonly class Placeholder
{
    /** Ratios outside these bounds are taken as these: a skeleton never as flat as a line nor taller than a screen. */
    private const float MIN_RATIO = 0.5;
    private const float MAX_RATIO = 4.0;

    /**
     * @param TranslatableInterface $label    what is being prepared, said to screen readers ("Diagram being prepared")
     * @param float|null            $ratio    the shape's width / height, null for lines only
     * @param int                   $lines    skeleton lines under the shape
     * @param string|null           $maxWidth the widest the shown block gets (a CSS length, as in app.css), null: the bubble's
     */
    public function __construct(
        public TranslatableInterface $label,
        public ?float $ratio = null,
        public int $lines = 0,
        public ?string $maxWidth = null,
    ) {
    }

    /** The shape's height as a percentage of its width (Bootstrap's `--bs-aspect-ratio`), null without a shape. */
    public function heightPercent(): ?string
    {
        if (null === $this->ratio) {
            return null;
        }

        return number_format(100 / clamp($this->ratio, self::MIN_RATIO, self::MAX_RATIO), 4, '.', '');
    }
}
