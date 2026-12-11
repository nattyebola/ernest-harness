<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Names written on a map without overlapping: each takes its box if it is free and inside the image, else it is left
 * out. Callers ask in order of importance, so a small town gives way to a country.
 */
final class Labels
{
    /** @var list<array{float, float, float, float}> */
    private array $taken = [];

    public function __construct(
        private readonly float $width,
        private readonly float $height,
    ) {
    }

    /** Reserves a box (a marker) so that no name covers it. */
    public function reserve(float $minX, float $minY, float $maxX, float $maxY): void
    {
        $this->taken[] = [$minX, $minY, $maxX, $maxY];
    }

    /**
     * The box of a text of that size whose anchor is at (x, y): middle, start or end.
     *
     * @return array{float, float, float, float}
     */
    public static function box(string $text, float $x, float $y, float $size, string $anchor = 'middle', float $spacing = 0.0): array
    {
        // An estimate: no font metrics in PHP; generous enough for capitals.
        $width = mb_strlen($text) * ($size * 0.6 + $spacing);
        $left = match ($anchor) {
            'start' => $x,
            'end' => $x - $width,
            default => $x - $width / 2,
        };

        return [$left, $y - $size * 0.8, $left + $width, $y + $size * 0.3];
    }

    /**
     * Takes the box if it is free; false when it overlaps another name or a marker, or leaves the image.
     *
     * @param array{float, float, float, float} $box
     */
    public function take(array $box): bool
    {
        if ($box[0] < 2 || $box[1] < 2 || $box[2] > $this->width - 2 || $box[3] > $this->height - 2) {
            return false;
        }
        foreach ($this->taken as $other) {
            if ($box[0] < $other[2] && $box[2] > $other[0] && $box[1] < $other[3] && $box[3] > $other[1]) {
                return false;
            }
        }
        $this->taken[] = $box;

        return true;
    }
}
