<?php

declare(strict_types=1);

namespace App\Map;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Turns Natural Earth's GeoJSON files into the atlas the maps are drawn from (data/natural-earth/, committed): per
 * layer and scale, an index (names, ranks, label points, boxes) and the shapes, so that a map reads
 * only what it shows.
 *
 * Kept: shapes, names in French, English and the local language, a rank to choose which names to show first. Dropped:
 * every other attribute. Coordinates are rounded to a thousandth of a degree (about 100 m, a quarter of a pixel on the
 * most detailed map) and the 1:10m shapes simplified by as much.
 *
 * Shapes of a feature, in the .bin file at the offset its index gives, deflated: int32 [parts, then for each part its
 * rings and each ring's length, then every x, y as the difference to the point before] in thousandths of a degree.
 */
final readonly class AtlasBuilder
{
    /** Thousandths of a degree. */
    public const int QUANTUM = 1000;

    public function __construct(private Filesystem $filesystem)
    {
    }

    /**
     * @return int bytes written
     */
    public function build(Layer $layer, Scale $scale, string $source, string $target): int
    {
        $collection = json_decode($this->filesystem->readFile($source), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($collection) && \is_array($collection['features'] ?? null));

        $index = [];
        $shapes = '';
        foreach ($collection['features'] as $feature) {
            \assert(\is_array($feature));
            /** @var array<string, mixed> $properties */
            $properties = array_change_key_case(\is_array($feature['properties'] ?? null) ? $feature['properties'] : []);
            $entry = $this->describe($layer, $properties);
            $geometry = \is_array($feature['geometry'] ?? null) ? $feature['geometry'] : null;
            if (null === $entry || null === $geometry) {
                continue;
            }

            if (Geometry::Point === $layer->geometry()) {
                $coordinates = $geometry['coordinates'] ?? null;
                \assert(\is_array($coordinates));
                $entry['a'] = [$this->round($coordinates[0]), $this->round($coordinates[1])];
                $index[] = $entry;
                continue;
            }

            $parts = $this->parts($geometry, Scale::Large === $scale);
            if ([] === $parts) {
                continue;
            }
            [$blob, $boxes] = $this->encode($parts);
            $entry['b'] = $this->union($boxes);
            $entry['parts'] = $boxes;
            if (Geometry::Polygon === $layer->geometry() && !isset($entry['l'])) {
                $entry['l'] = $this->labelOf($parts, $boxes);
            }
            $entry['o'] = \strlen($shapes);
            $entry['s'] = \strlen($blob);
            $shapes .= $blob;
            $index[] = $entry;
        }

        $json = json_encode(['f' => $index], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
        $this->filesystem->dumpFile($target.'.json', $json);
        if (Geometry::Point !== $layer->geometry()) {
            $this->filesystem->dumpFile($target.'.bin', $shapes);
        }

        return \strlen($json) + \strlen($shapes);
    }

    /**
     * The attributes kept for a feature, or null to drop it (a point without a name).
     *
     * @param array<string, mixed> $p Natural Earth's properties, keys lower case
     *
     * @return array<string, mixed>|null
     */
    private function describe(Layer $layer, array $p): ?array
    {
        $names = array_filter([
            'fr' => $this->text($p['name_fr'] ?? null),
            'en' => $this->text($p['name_en'] ?? null),
            'local' => $this->text($p['name'] ?? null),
            // Rivers: another name of the same river ("Rhin" is "Rhein"), to join its pieces.
            'alt' => Layer::Rivers === $layer ? $this->text($p['name_alt'] ?? null) : null,
        ], static fn (?string $name): bool => null !== $name);

        $entry = ['n' => $names];
        switch ($layer) {
            case Layer::Countries:
                $entry['r'] = $this->int($p['labelrank'] ?? 9);
                $entry['c'] = $this->text($p['adm0_a3'] ?? null);
                $entry['l'] = [$this->round($p['label_x'] ?? 0), $this->round($p['label_y'] ?? 0)];
                break;
            case Layer::Provinces:
                $entry['r'] = $this->int($p['labelrank'] ?? 9);
                $entry['c'] = $this->text($p['adm0_a3'] ?? null);
                $group = $this->text($p['region'] ?? null);
                if (null !== $group && !\in_array($group, $names, true)) {
                    $entry['g'] = $group;
                }
                if (is_numeric($p['longitude'] ?? null) && is_numeric($p['latitude'] ?? null)) {
                    $entry['l'] = [$this->round($p['longitude']), $this->round($p['latitude'])];
                }
                break;
            case Layer::Peaks:
                if ([] === $names) {
                    return null;
                }
                $entry['r'] = $this->int($p['scalerank'] ?? 9);
                $entry['e'] = $this->int($p['elevation'] ?? 0);
                $entry['k'] = $this->text($p['featurecla'] ?? null);
                break;
            case Layer::Cities:
                if ([] === $names) {
                    return null;
                }
                $entry['r'] = $this->int($p['scalerank'] ?? 9);
                $entry['pop'] = $this->int($p['pop_max'] ?? 0);
                $entry['c'] = $this->text($p['adm0_a3'] ?? null);
                if (1 === $this->int($p['adm0cap'] ?? 0)) {
                    $entry['cap'] = true;
                }
                break;
            default:
                $entry['r'] = $this->int($p['scalerank'] ?? 9);
                $class = $this->text($p['featurecla'] ?? null);
                if (\in_array($layer, [Layer::Marine, Layer::Landforms], true) && null !== $class) {
                    $entry['k'] = $class;
                }
        }

        return $entry;
    }

    /**
     * The parts of a shape (a polygon with its holes, or a line), each a list of rings in thousandths of a degree,
     * closing points dropped, simplified on the most detailed scale.
     *
     * @param array<mixed> $geometry
     *
     * @return list<list<list<int>>>
     */
    private function parts(array $geometry, bool $simplify): array
    {
        $coordinates = $geometry['coordinates'] ?? [];
        \assert(\is_array($coordinates));
        $polygons = match ($geometry['type'] ?? null) {
            'Polygon' => [$coordinates],
            'MultiPolygon' => $coordinates,
            'LineString' => [[$coordinates]],
            'MultiLineString' => array_map(static fn (mixed $line): array => [$line], $coordinates),
            default => [],
        };
        $closed = \in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true);

        $parts = [];
        foreach ($polygons as $polygon) {
            \assert(\is_array($polygon));
            $rings = [];
            foreach ($polygon as $ring) {
                \assert(\is_array($ring));
                $points = [];
                foreach ($ring as $point) {
                    \assert(\is_array($point));
                    $x = (int) round($this->float($point[0] ?? 0) * self::QUANTUM);
                    $y = (int) round($this->float($point[1] ?? 0) * self::QUANTUM);
                    $count = \count($points);
                    if ($count >= 2 && $points[$count - 2] === $x && $points[$count - 1] === $y) {
                        continue;
                    }
                    $points[] = $x;
                    $points[] = $y;
                }
                if ($closed && \count($points) >= 4 && $points[0] === $points[\count($points) - 2] && $points[1] === $points[\count($points) - 1]) {
                    array_splice($points, -2);
                }
                if ($simplify) {
                    $points = array_map(intval(...), Geo::simplify($points, 1.0));
                }
                if (\count($points) >= ($closed ? 6 : 4)) {
                    $rings[] = $points;
                } elseif ([] === $rings) {
                    // The outer ring vanished: so do its holes.
                    break;
                }
            }
            if ([] !== $rings) {
                $parts[] = $rings;
            }
        }

        return $parts;
    }

    /**
     * @param list<list<list<int>>> $parts
     *
     * @return array{string, list<list<float>>} the deflated shapes, and each part's box and area (degrees)
     */
    private function encode(array $parts): array
    {
        $header = [\count($parts)];
        $deltas = [];
        $boxes = [];
        $x = 0;
        $y = 0;
        foreach ($parts as $rings) {
            $header[] = \count($rings);
            foreach ($rings as $ring) {
                $header[] = intdiv(\count($ring), 2);
                for ($i = 0, $n = \count($ring); $i < $n; $i += 2) {
                    $deltas[] = $ring[$i] - $x;
                    $deltas[] = $ring[$i + 1] - $y;
                    $x = $ring[$i];
                    $y = $ring[$i + 1];
                }
            }
            [$minX, $minY, $maxX, $maxY] = Geo::bounds($rings[0]);
            $q = self::QUANTUM;
            $boxes[] = [$minX / $q, $minY / $q, $maxX / $q, $maxY / $q, round(Geo::area($rings[0]) / $q / $q, 4)];
        }

        $blob = gzdeflate(pack('l*', ...$header, ...$deltas), 9);
        \assert(false !== $blob);

        return [$blob, $boxes];
    }

    /**
     * The label point of the largest part.
     *
     * @param list<list<list<int>>> $parts
     * @param list<list<float>>     $boxes
     *
     * @return array{float, float}
     */
    private function labelOf(array $parts, array $boxes): array
    {
        $largest = 0;
        foreach ($boxes as $i => $box) {
            if ($box[4] > $boxes[$largest][4]) {
                $largest = $i;
            }
        }
        [$x, $y] = Geo::labelPoint($parts[$largest][0]);

        return [round($x / self::QUANTUM, 3), round($y / self::QUANTUM, 3)];
    }

    /**
     * @param list<list<float>> $boxes
     *
     * @return list<float>
     */
    private function union(array $boxes): array
    {
        $union = [\INF, \INF, -\INF, -\INF];
        foreach ($boxes as $box) {
            $union = [min($union[0], $box[0]), min($union[1], $box[1]), max($union[2], $box[2]), max($union[3], $box[3])];
        }

        return $union;
    }

    private function round(mixed $degrees): float
    {
        return round($this->float($degrees), 3);
    }

    private function float(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
