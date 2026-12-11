<?php

declare(strict_types=1);

namespace App\Map;

/**
 * A place as written in a ```map block: a name ("Lyon"), a name with its coordinates ("Camargue (43.5, 4.6)"), or
 * coordinates alone ("(43.5, 4.6)"), latitude first as people say it.
 */
final readonly class PlaceRef
{
    public function __construct(
        public string $name,
        public ?float $latitude = null,
        public ?float $longitude = null,
    ) {
    }

    public static function parse(string $text): ?self
    {
        $text = trim($text);
        $number = '[-+]?\d{1,3}(?:\.\d+)?';
        if (1 !== preg_match('/^(.*?)\s*(?:\(\s*('.$number.')\s*[,;\s]\s*('.$number.')\s*\))?$/u', $text, $match)) {
            return null;
        }
        $name = trim($match[1]);
        if (!isset($match[2], $match[3])) {
            // A name alone: no parenthesis may be left in it (coordinates written another way).
            return '' === $name || str_contains($name, '(') || str_contains($name, ')') ? null : new self($name);
        }

        $latitude = (float) $match[2];
        $longitude = (float) $match[3];
        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return new self($name, $latitude, $longitude);
    }

    public function hasCoordinates(): bool
    {
        return null !== $this->latitude && null !== $this->longitude;
    }
}
