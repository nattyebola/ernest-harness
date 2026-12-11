<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Finds the places a ```map block names in the atlas (names first, coordinates only for a place
 * the atlas does not know), offline: countries, French régions and other groups of provinces, seas, ranges and other
 * landforms, cities, lakes, rivers, provinces, peaks, in their French, English or local name, accents and case ignored,
 * with or without the generic word ("Méditerranée" finds "mer Méditerranée").
 *
 * Several matches: the one inside the map's frame when the block gives one ("Tripoli" in a map of Lebanon), then the kind
 * of place in the order above, then the most important (a capital before a village).
 *
 * Highlighted places (highlighted()) are looked for as shapes: cities and peaks, which would only be a dot, come after
 * every other kind ("São Paulo" is the state), and a name of two kinds takes the kind of the other places of its line
 * ("Amazonas, Pará, Acre" are states, "Loire, Seine, Rhône" rivers).
 *
 * @phpstan-import-type Feature from AtlasLayer
 *
 * @phpstan-type Candidate array{kind: string, priority: int, layer: Layer, ids: list<int>, rank: float}
 */
final class Gazetteer
{
    /** Order of preference between kinds of places with the same name. */
    private const array PRIORITY = [
        'countries' => 0,
        'groups' => 1,
        'marine' => 2,
        'landforms' => 3,
        'cities' => 4,
        'lakes' => 5,
        'rivers' => 6,
        'provinces' => 7,
        'peaks' => 8,
    ];

    /**
     * Words that only say what kind of place it is, dropped from both sides to match the rest.
     */
    private const array GENERIC = [
        'le', 'la', 'les', 'l', 'the', 'du', 'de', 'des', 'd', 'of',
        'mer', 'ocean', 'golfe', 'baie', 'detroit', 'manche', 'sea', 'gulf', 'bay', 'strait',
        'lac', 'lake', 'fleuve', 'riviere', 'river',
        'mont', 'monts', 'montagnes', 'massif', 'chaine', 'mount', 'mountains', 'range', 'mts',
        'desert', 'plateau', 'ile', 'iles', 'island', 'islands', 'peninsule', 'peninsula',
        'region', 'departement', 'province', 'state', 'etat',
    ];

    /**
     * Common names of countries that Natural Earth only gives in a formal or rarer form, by ISO alpha-3 code (the
     * atlas's `c`): its French name for China is "République populaire de Chine", so "Chine" found nothing (a map
     * lost China). Add a name here when a map misses a country its usual name should find.
     */
    private const array ALIASES = [
        'BIH' => ['Bosnie'],
        'BLR' => ['Bélarus'],
        'CAF' => ['Centrafrique'],
        'CHN' => ['Chine'],
        'COD' => ['RDC', 'Congo-Kinshasa', 'DR Congo', 'DRC'],
        'COG' => ['Congo-Brazzaville'],
        'CZE' => ['République tchèque', 'Czech Republic'],
        'FSM' => ['Micronésie'],
        'GBR' => ['Grande-Bretagne', 'Great Britain', 'UK'],
        'KGZ' => ['Kirghizstan'],
        'MKD' => ['Macédoine'],
        'SWZ' => ['Swaziland'],
        'USA' => ['États-Unis d\'Amérique', 'United States', 'USA'],
    ];

    /** Kinds that are a single point: a highlight looks for them last. */
    private const array POINTS = ['cities', 'peaks'];

    /** @var array<string, list<Candidate>>|null */
    private ?array $names = null;

    /** @var array<string, list<Candidate>>|null */
    private ?array $cores = null;

    public function __construct(private readonly OpenAtlas $atlas)
    {
    }

    /**
     * @param array{float, float, float, float}|null $bias the frame the block asked for, if any
     */
    public function find(PlaceRef $ref, ?array $bias = null): ?Place
    {
        return $this->best($ref, $bias)[1] ?? null;
    }

    /**
     * The places of one `highlight:` line, in its order, null for those not found.
     *
     * @param list<PlaceRef>                         $refs
     * @param array{float, float, float, float}|null $bias the frame the block asked for, if any
     *
     * @return list<Place|null>
     */
    public function highlighted(array $refs, ?array $bias = null): array
    {
        // First the kind most places of the line are when looked for alone, then each place again, that kind first.
        $kinds = [];
        foreach ($refs as $ref) {
            $kind = $this->best($ref, $bias, shapes: true)[0]['kind'] ?? null;
            if (null !== $kind) {
                $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
            }
        }
        arsort($kinds);
        $counts = array_values($kinds);
        // A tie says nothing ("France, Loire": the Loire stays a river).
        $prefer = [] !== $counts && (1 === \count($counts) || $counts[0] > $counts[1]) ? array_key_first($kinds) : null;

        return array_map(fn (PlaceRef $ref): ?Place => $this->best($ref, $bias, shapes: true, prefer: $prefer)[1] ?? null, $refs);
    }

    /**
     * The best match for a name and where it comes from (no candidate for coordinates given in the block).
     *
     * @param array{float, float, float, float}|null $bias
     * @param bool                                   $shapes cities and peaks last (a highlight)
     * @param string|null                            $prefer a kind to take first among names of several kinds
     *
     * @return array{Candidate|null, Place}|null
     */
    private function best(PlaceRef $ref, ?array $bias, bool $shapes = false, ?string $prefer = null): ?array
    {
        if ($ref->hasCoordinates()) {
            return [null, Place::at($ref->name, (float) $ref->longitude, (float) $ref->latitude)];
        }

        $this->index();
        $key = self::normalize($ref->name);
        $candidates = $this->names[$key] ?? $this->cores[self::core($key)] ?? [];
        if ([] === $candidates) {
            return null;
        }

        // Sort key, smallest first: outside the frame, not the preferred kind, a point in a highlight, priority, rank.
        $order = static fn (array $candidate, Place $place): array => [
            null !== $bias && !self::inside($place, $bias),
            null !== $prefer && $candidate['kind'] !== $prefer,
            $shapes && \in_array($candidate['kind'], self::POINTS, true),
            $candidate['priority'],
            $candidate['rank'],
        ];
        $places = array_map(fn (array $candidate): array => [$candidate, $this->place($ref->name, $candidate)], $candidates);
        usort($places, static fn (array $a, array $b): int => $order(...$a) <=> $order(...$b));

        return $places[0];
    }

    /**
     * Lower case, without accents, apostrophes and hyphens as spaces: "Provence-Alpes-Côte-d'Azur" is
     * "provence alpes cote d azur". Text from the model: mb_* and preg_*, never u() (see AGENTS.md).
     */
    public static function normalize(string $name): string
    {
        $name = \Normalizer::normalize(mb_strtolower(trim($name)), \Normalizer::FORM_D);
        $name = preg_replace('/\p{Mn}+/u', '', \is_string($name) ? $name : '') ?? '';
        $name = preg_replace('/[\'’‘`\-‐–—.]+/u', ' ', $name) ?? $name;

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    /** A normalized name without its generic words ("mer mediterranee" is "mediterranee"); empty when nothing is left. */
    public static function core(string $normalized): string
    {
        $words = array_values(array_filter(explode(' ', $normalized), static fn (string $word): bool => !\in_array($word, self::GENERIC, true)));

        return implode(' ', $words);
    }

    /**
     * The main box of a polygon feature: its largest part, with the parts near it (Corsica with France, not French
     * Guiana); a map of France shows France.
     *
     * @param Feature $feature
     *
     * @return array{float, float, float, float}
     */
    public static function mainBox(array $feature): array
    {
        $parts = $feature['parts'] ?? [];
        if ([] === $parts) {
            return $feature['b'] ?? [0.0, 0.0, 0.0, 0.0];
        }
        usort($parts, static fn (array $a, array $b): int => $b[4] <=> $a[4]);
        [$minX, $minY, $maxX, $maxY] = $parts[0];
        $marginX = ($maxX - $minX) / 2;
        $marginY = ($maxY - $minY) / 2;
        $box = [$minX, $minY, $maxX, $maxY];
        foreach ($parts as $part) {
            $cx = ($part[0] + $part[2]) / 2;
            $cy = ($part[1] + $part[3]) / 2;
            if ($cx >= $minX - $marginX && $cx <= $maxX + $marginX && $cy >= $minY - $marginY && $cy <= $maxY + $marginY) {
                $box = [min($box[0], $part[0]), min($box[1], $part[1]), max($box[2], $part[2]), max($box[3], $part[3])];
            }
        }

        return $box;
    }

    /**
     * @param Candidate $candidate
     */
    private function place(string $name, array $candidate): Place
    {
        $layer = $this->atlas->layer($candidate['layer']);
        $features = array_map(static fn (int $id): array => $layer->features[$id], $candidate['ids']);

        if (Geometry::Point === $candidate['layer']->geometry()) {
            $at = $features[0]['a'] ?? [0.0, 0.0];

            return Place::at($name, $at[0], $at[1]);
        }

        $box = null;
        $labels = [];
        foreach ($features as $feature) {
            $main = self::mainBox($feature);
            $box = null === $box ? $main : [min($box[0], $main[0]), min($box[1], $main[1]), max($box[2], $main[2]), max($box[3], $main[3])];
            if (\is_array($feature['l'] ?? null)) {
                $labels[] = $feature['l'];
            }
        }
        \assert(null !== $box);
        // A group or a river in several pieces: the mean of their label points, else the middle of the box.
        [$longitude, $latitude] = [] === $labels
            ? [($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2]
            : [array_sum(array_column($labels, 0)) / \count($labels), array_sum(array_column($labels, 1)) / \count($labels)];
        if (Layer::Rivers === $candidate['layer']) {
            [$longitude, $latitude] = [($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2];
        }

        return new Place($name, (float) $longitude, (float) $latitude, $box, array_map(
            static fn (int $id): array => [$candidate['layer'], $id],
            $candidate['ids'],
        ));
    }

    /**
     * @param array{float, float, float, float} $box
     */
    private static function inside(Place $place, array $box): bool
    {
        return $place->longitude >= $box[0] && $place->longitude <= $box[2] && $place->latitude >= $box[1] && $place->latitude <= $box[3];
    }

    private function index(): void
    {
        if (null !== $this->names) {
            return;
        }
        $this->names = [];
        $this->cores = [];

        foreach ([Layer::Countries, Layer::Marine, Layer::Landforms, Layer::Cities, Layer::Lakes, Layer::Provinces, Layer::Peaks] as $layer) {
            foreach ($this->atlas->layer($layer)->features as $id => $feature) {
                $rank = (float) $feature['r'];
                if (Layer::Cities === $layer) {
                    // Among cities of the same rank, the most populated (Tripoli, Libya before Tripoli, Greece).
                    $rank -= log10(1 + (int) ($feature['pop'] ?? 0)) / 10;
                }
                $aliases = Layer::Countries === $layer ? self::ALIASES[$feature['c'] ?? ''] ?? [] : [];
                $this->add([...$this->names($feature), ...$aliases], $layer->value, $layer, [$id], $rank);
            }
        }

        // French régions and other groups of provinces: all their provinces together.
        $groups = [];
        foreach ($this->atlas->layer(Layer::Provinces)->features as $id => $feature) {
            if (isset($feature['g'])) {
                $groups[$feature['g'].'|'.($feature['c'] ?? '')][] = $id;
            }
        }
        foreach ($groups as $key => $ids) {
            if (\count($ids) > 1) {
                $this->add([explode('|', $key)[0]], 'groups', Layer::Provinces, $ids, 5.0);
            }
        }

        // A river is drawn in pieces named in different languages ("Rhin", "Rhein"): pieces sharing a name are one
        // river, and any of its names finds all of them.
        $rivers = $this->atlas->layer(Layer::Rivers)->features;
        $byName = [];
        foreach ($rivers as $id => $feature) {
            foreach ($this->names($feature) as $name) {
                $byName[self::normalize($name)][] = $id;
            }
        }
        $root = array_combine(array_keys($rivers), array_keys($rivers));
        $find = static function (int $id) use (&$root): int {
            while ($root[$id] !== $id) {
                $id = $root[$id] = $root[$root[$id]];
            }

            return $id;
        };
        foreach ($byName as $ids) {
            foreach ($ids as $id) {
                $root[$find($id)] = $find($ids[0]);
            }
        }
        $river = [];
        foreach (array_keys($rivers) as $id) {
            $river[$find($id)][] = $id;
        }
        foreach ($byName as $name => $ids) {
            $all = $river[$find($ids[0])];
            $this->add([$name], 'rivers', Layer::Rivers, $all, min(array_map(static fn (int $id): float => (float) ($rivers[$id]['r'] ?? 9), $all)));
        }
    }

    /**
     * @param list<string> $names
     * @param list<int>    $ids
     */
    private function add(array $names, string $kind, Layer $layer, array $ids, float $rank): void
    {
        $candidate = ['kind' => $kind, 'priority' => self::PRIORITY[$kind], 'layer' => $layer, 'ids' => $ids, 'rank' => $rank];
        $keys = [];
        $cores = [];
        foreach ($names as $name) {
            $key = self::normalize($name);
            if ('' === $key) {
                continue;
            }
            $keys[$key] = true;
            $core = self::core($key);
            if ('' !== $core) {
                $cores[$core] = true;
            }
        }
        foreach (array_keys($keys) as $key) {
            $this->names[$key][] = $candidate;
        }
        foreach (array_keys($cores) as $core) {
            $this->cores[$core][] = $candidate;
        }
    }

    /**
     * @param Feature $feature
     *
     * @return list<string>
     */
    private function names(array $feature): array
    {
        return array_values($feature['n']);
    }
}
