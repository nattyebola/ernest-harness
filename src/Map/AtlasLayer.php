<?php

declare(strict_types=1);

namespace App\Map;

use Symfony\Component\Filesystem\Filesystem;

/**
 * One layer of the atlas at one scale, opened for one map (Atlas::layer()): its features' attributes, and their shapes
 * read when asked (AtlasBuilder describes the format).
 *
 * A feature: `n` names (fr, en, local), `r` rank (0 the most important), `l` label point [lon, lat], `b` box
 * [min lon, min lat, max lon, max lat] and `parts` each part's box and area; points have `a` [lon, lat]. Some layers add
 * `c` the country's code, `g` the group (a French département's région), `k` the class (sea, bay, range…), `pop`,
 * `cap` (a capital), `e` (elevation).
 *
 * @phpstan-type Feature array{
 *     n: array<string, string>,
 *     r: int,
 *     l?: array{float, float},
 *     a?: array{float, float},
 *     b?: array{float, float, float, float},
 *     parts?: list<array{float, float, float, float, float}>,
 *     o?: int,
 *     s?: int,
 *     c?: string|null,
 *     g?: string,
 *     k?: string,
 *     pop?: int,
 *     cap?: bool,
 *     e?: int,
 * }
 */
final class AtlasLayer
{
    private ?string $shapes = null;

    /**
     * @param list<Feature> $features
     */
    public function __construct(
        public readonly Layer $layer,
        public readonly array $features,
        private readonly ?string $shapesFile,
        private readonly Filesystem $filesystem,
    ) {
    }

    /**
     * The shapes of a feature: its parts, each a list of rings [lon0, lat0, lon1, lat1, …] in degrees.
     *
     * @return list<list<list<float>>>
     */
    public function shapes(int $feature): array
    {
        $entry = $this->features[$feature];
        if (null === $this->shapesFile || !isset($entry['o'], $entry['s'])) {
            return [];
        }
        $this->shapes ??= $this->filesystem->readFile($this->shapesFile);
        $packed = gzinflate(substr($this->shapes, $entry['o'], $entry['s']));
        \assert(false !== $packed);
        /** @var list<int> $ints */
        $ints = array_values(unpack('l*', $packed) ?: []);

        $at = 0;
        $partCount = $ints[$at++];
        $lengths = [];
        for ($p = 0; $p < $partCount; ++$p) {
            $ringCount = $ints[$at++];
            $rings = [];
            for ($r = 0; $r < $ringCount; ++$r) {
                $rings[] = $ints[$at++];
            }
            $lengths[] = $rings;
        }

        $parts = [];
        $x = 0;
        $y = 0;
        $q = AtlasBuilder::QUANTUM;
        foreach ($lengths as $rings) {
            $part = [];
            foreach ($rings as $length) {
                $ring = [];
                for ($i = 0; $i < $length; ++$i) {
                    $x += $ints[$at++];
                    $y += $ints[$at++];
                    $ring[] = $x / $q;
                    $ring[] = $y / $q;
                }
                $part[] = $ring;
            }
            $parts[] = $part;
        }

        return $parts;
    }
}
