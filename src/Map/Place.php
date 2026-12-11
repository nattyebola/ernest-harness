<?php

declare(strict_types=1);

namespace App\Map;

/**
 * A place found for a PlaceRef: where to put its marker, the box a map needs to show it, and the atlas features to
 * colour when it is highlighted (none for a city or coordinates).
 */
final readonly class Place
{
    /**
     * @param array{float, float, float, float} $box      min lon, min lat, max lon, max lat
     * @param list<array{Layer, int}>           $features the atlas features it stands for (1:10m)
     */
    public function __construct(
        public string $name,
        public float $longitude,
        public float $latitude,
        public array $box,
        public array $features = [],
    ) {
    }

    public static function at(string $name, float $longitude, float $latitude): self
    {
        return new self($name, $longitude, $latitude, [$longitude, $latitude, $longitude, $latitude]);
    }
}
