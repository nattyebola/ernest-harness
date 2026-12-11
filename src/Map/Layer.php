<?php

declare(strict_types=1);

namespace App\Map;

/**
 * A layer of the atlas (Natural Earth, data/natural-earth/): what it draws, at which scales it exists, and the source
 * file each scale is built from (app:maps:build).
 */
enum Layer: string
{
    case Countries = 'countries';
    /** States, provinces, départements (French ones carry their région as a group). */
    case Provinces = 'provinces';
    case Lakes = 'lakes';
    case Rivers = 'rivers';
    /** Oceans, seas, bays, straits. */
    case Marine = 'marine';
    /** Mountain ranges, deserts, plateaus, peninsulas, islands. */
    case Landforms = 'landforms';
    case Peaks = 'peaks';
    case Cities = 'cities';

    /**
     * @return list<Scale>
     */
    public function scales(): array
    {
        return match ($this) {
            self::Countries, self::Lakes, self::Rivers => Scale::cases(),
            default => [Scale::Large],
        };
    }

    public function geometry(): Geometry
    {
        return match ($this) {
            self::Rivers => Geometry::Line,
            self::Peaks, self::Cities => Geometry::Point,
            default => Geometry::Polygon,
        };
    }

    /** The Natural Earth GeoJSON file of this layer at that scale (without its directory). */
    public function source(Scale $scale): string
    {
        return \sprintf('ne_%s_%s.geojson', $scale->value, match ($this) {
            self::Countries => 'admin_0_countries',
            self::Provinces => 'admin_1_states_provinces',
            self::Lakes => 'lakes',
            self::Rivers => 'rivers_lake_centerlines',
            self::Marine => 'geography_marine_polys',
            self::Landforms => 'geography_regions_polys',
            self::Peaks => 'geography_regions_elevation_points',
            self::Cities => 'populated_places',
        });
    }

    /** Base name of the built files: `<name>.json` (the index), `<name>.bin` (the shapes, none for points). */
    public function file(Scale $scale): string
    {
        return $this->value.'-'.$scale->value;
    }
}
