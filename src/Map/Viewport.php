<?php

declare(strict_types=1);

namespace App\Map;

/**
 * What a map shows and how: a projection, the area of the Earth in the image, and the image's size in pixels.
 *
 * Mercator for a country or a continent (the shapes most people know, north up, a scale bar that holds across the map);
 * Equal Earth for the world or near the poles, where Mercator swells.
 */
final readonly class Viewport
{
    public const int WIDTH = 640;

    /** Height over width: neither a strip nor a tower. */
    private const float MIN_RATIO = 0.5;
    private const float MAX_RATIO = 1.15;

    /** Equal Earth's constants (Šavrič, Patterson, Jenny 2018). */
    private const float A1 = 1.340264;
    private const float A2 = -0.081106;
    private const float A3 = 0.000893;
    private const float A4 = 0.003796;

    /**
     * @param array{float, float, float, float} $box    the longitudes and latitudes the map may touch (min lon, min lat, max lon, max lat)
     * @param array{float, float}               $origin projected x of the left edge, y of the top edge
     */
    private function __construct(
        public bool $mercator,
        public array $box,
        private array $origin,
        private float $scale,
        public int $height,
    ) {
    }

    /**
     * @param array{float, float, float, float} $frame what must be seen (min lon, min lat, max lon, max lat)
     */
    public static function around(array $frame, bool $world = false): self
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $frame;
        $mercator = !$world && $maxLon - $minLon <= 150 && $maxLat <= 78 && $minLat >= -70;

        // The frame's projected bounds, its edges sampled (Equal Earth curves the meridians).
        $xs = [];
        $ys = [];
        for ($i = 0; $i <= 16; ++$i) {
            $lon = $minLon + ($maxLon - $minLon) * $i / 16;
            $lat = $minLat + ($maxLat - $minLat) * $i / 16;
            foreach ([[$lon, $minLat], [$lon, $maxLat], [$minLon, $lat], [$maxLon, $lat]] as [$x, $y]) {
                [$px, $py] = self::raw($mercator, $x, $y);
                $xs[] = $px;
                $ys[] = $py;
            }
        }
        $left = min($xs);
        $right = max($xs);
        $bottom = min($ys);
        $top = max($ys);

        // Widen the short side to keep the image's proportions within bounds.
        $width = $right - $left;
        $height = $top - $bottom;
        if ($height < $width * self::MIN_RATIO) {
            $grow = ($width * self::MIN_RATIO - $height) / 2;
            $top += $grow;
            $bottom -= $grow;
        } elseif ($height > $width * self::MAX_RATIO) {
            $grow = ($height / self::MAX_RATIO - $width) / 2;
            $left -= $grow;
            $right += $grow;
        }
        $scale = self::WIDTH / ($right - $left);
        $pixels = (int) ceil(($top - $bottom) * $scale);

        if ($mercator) {
            // Exact: Mercator inverts simply.
            $box = [
                rad2deg($left), rad2deg(atan(sinh($bottom))),
                rad2deg($right), rad2deg(atan(sinh($top))),
            ];
        } else {
            // Equal Earth has no simple inverse: what the frame asked for, widened generously; the drawing clips.
            $spanLon = ($maxLon - $minLon) / 2;
            $spanLat = ($maxLat - $minLat) / 2;
            $box = $world ? [-180.0, -90.0, 180.0, 90.0] : [
                max(-180.0, $minLon - $spanLon), max(-90.0, $minLat - $spanLat),
                min(180.0, $maxLon + $spanLon), min(90.0, $maxLat + $spanLat),
            ];
        }

        return new self($mercator, $box, [$left, $top], $scale, $pixels);
    }

    /**
     * @return array{float, float} pixels from the top left corner
     */
    public function project(float $longitude, float $latitude): array
    {
        [$x, $y] = self::raw($this->mercator, $longitude, $latitude);

        return [($x - $this->origin[0]) * $this->scale, ($this->origin[1] - $y) * $this->scale];
    }

    /**
     * Rings in degrees to pixels.
     *
     * @param list<float> $ring [lon0, lat0, lon1, lat1, …]
     *
     * @return list<float>
     */
    public function projectRing(array $ring): array
    {
        $out = [];
        for ($i = 0, $n = \count($ring); $i < $n; $i += 2) {
            [$x, $y] = $this->project($ring[$i], $ring[$i + 1]);
            $out[] = $x;
            $out[] = $y;
        }

        return $out;
    }

    /**
     * @param list<float> $box min lon, min lat, max lon, max lat (more values ignored)
     */
    public function touches(array $box): bool
    {
        return $box[0] <= $this->box[2] && $box[2] >= $this->box[0] && $box[1] <= $this->box[3] && $box[3] >= $this->box[1];
    }

    /** Degrees of longitude across the image, to choose the atlas' scale and what to label. */
    public function longitudes(): float
    {
        return $this->box[2] - $this->box[0];
    }

    /**
     * Kilometres per pixel along the parallel through the middle of the map (Mercator only).
     */
    public function kilometresPerPixel(): ?float
    {
        if (!$this->mercator) {
            return null;
        }
        $latitude = deg2rad(($this->box[1] + $this->box[3]) / 2);

        return 6371.0 * cos($latitude) / $this->scale;
    }

    /**
     * @return array{float, float} x, y in radians-like units, y up
     */
    private static function raw(bool $mercator, float $longitude, float $latitude): array
    {
        $lambda = deg2rad($longitude);
        if ($mercator) {
            $phi = deg2rad(clamp($latitude, -85.0, 85.0));

            return [$lambda, log(tan(M_PI / 4 + $phi / 2))];
        }

        $theta = asin(sqrt(3) / 2 * sin(deg2rad($latitude)));
        $t2 = $theta * $theta;
        $t6 = $t2 * $t2 * $t2;

        return [
            $lambda * cos($theta) / (sqrt(3) / 2 * (self::A1 + 3 * self::A2 * $t2 + $t6 * (7 * self::A3 + 9 * self::A4 * $t2))),
            $theta * (self::A1 + self::A2 * $t2 + $t6 * (self::A3 + self::A4 * $t2)),
        ];
    }
}
