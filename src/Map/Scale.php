<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Natural Earth's three scales: 1:10m for a country or a region, 1:50m for a continent, 1:110m for the world.
 */
enum Scale: string
{
    case Large = '10m';
    case Medium = '50m';
    case Small = '110m';

    /**
     * The scale that fits a map showing this many degrees of longitude: more detail than the image can show only
     * costs time and bytes.
     */
    public static function forSpan(float $longitudes): self
    {
        return match (true) {
            $longitudes > 120 => self::Small,
            $longitudes > 30 => self::Medium,
            default => self::Large,
        };
    }
}
