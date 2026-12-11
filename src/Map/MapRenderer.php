<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Draws a ```map block (MapRequest) as an SVG on a Natural Earth background: land, borders,
 * lakes and rivers at the scale the map needs, names of countries, seas, ranges, cities and peaks where they fit, then
 * what the model asked for: highlighted places, areas, lines and arrows in colours of their own, numbered points.
 *
 * Everything is drawn by the server, nothing loads from elsewhere: the page shows the SVG as an image (MapBlock).
 *
 * @phpstan-import-type Feature from AtlasLayer
 */
final readonly class MapRenderer
{
    /** Part of the key of the maps kept in `maps.cache`: raise it when a change alters how a map looks. */
    public const int VERSION = 5;

    /** Okabe–Ito, then Tol's muted colours: told apart by most colour-blind readers, readable on land and sea. */
    private const array COLORS = ['#d55e00', '#0072b2', '#009e73', '#cc79a7', '#e69f00', '#882255', '#44aa99', '#332288', '#999933', '#aa4499', '#117733', '#661100'];

    private const string POINT = '#b2182b';
    private const string SEA = '#d4e8f6';
    private const string LAND = '#f6f1e4';
    private const string BORDER = '#9a8d74';
    private const string PROVINCE = '#c4b9a3';
    private const string WATER = '#6fa8d6';
    private const string INK = '#2f2a24';

    private const string FONT = "system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

    /** Detail below this many pixels is dropped. */
    private const float TOLERANCE = 0.4;

    /** The whole world, without most of Antarctica (most world maps stop there too). */
    private const array WORLD = [-180.0, -58.0, 180.0, 84.0];

    public function __construct(private Atlas $atlas)
    {
    }

    public function render(MapRequest $request, string $locale): RenderedMap
    {
        $language = substr($locale, 0, 2);
        $atlas = new OpenAtlas($this->atlas);
        $gazetteer = new Gazetteer($atlas);
        $missing = [];
        $declared = $this->declared($request);

        // The frame the block asked for, if any: also a hint to tell places of the same name apart.
        $frame = null;
        // Countries whose provinces are drawn: those the block frames or highlights.
        $focus = [];
        foreach ($request->frame ?? [] as $ref) {
            $place = $gazetteer->find($this->known($ref, $declared));
            if (!$place instanceof Place) {
                $missing[] = $ref->name;
                continue;
            }
            $frame = $this->union($frame, $place->box);
            $focus = array_merge($focus, $this->countriesOf($atlas, $place));
        }

        /** @var list<array{Annotation, list<Place>}> $resolved */
        $resolved = [];
        $covered = null;
        foreach ($request->annotations as $annotation) {
            $places = [];
            $refs = array_map(fn (PlaceRef $ref): PlaceRef => $this->known($ref, $declared), $annotation->places);
            $found = AnnotationKind::Highlight === $annotation->kind
                ? $gazetteer->highlighted($refs, $frame)
                : array_map(static fn (PlaceRef $ref): ?Place => $gazetteer->find($ref, $frame), $refs);
            foreach ($annotation->places as $i => $ref) {
                $place = $found[$i];
                if (!$place instanceof Place) {
                    $missing[] = $ref->name;
                    continue;
                }
                $places[] = $place;
                if (AnnotationKind::Highlight === $annotation->kind) {
                    $focus = array_merge($focus, $this->countriesOf($atlas, $place));
                }
                $covered = $this->union($covered, AnnotationKind::Highlight === $annotation->kind ? $place->box : [$place->longitude, $place->latitude, $place->longitude, $place->latitude]);
            }
            if (\count($places) >= $annotation->kind->minPlaces()) {
                $resolved[] = [$annotation, $places];
            }
        }

        $viewport = $this->viewport([] === $request->frame ? null : ($frame ?? $covered));
        $scale = Scale::forSpan($viewport->longitudes());
        $svg = new SvgMap($viewport, self::FONT);
        $labels = new Labels(Viewport::WIDTH, $viewport->height);

        $countries = $this->background($svg, $atlas, $viewport, $scale, array_values(array_unique($focus)));
        $legend = $this->annotations($svg, $atlas, $viewport, $labels, $resolved);
        $svg->scaleBar($labels, $locale);
        $this->names($svg, $atlas, $viewport, $labels, $countries, $language);

        return new RenderedMap($svg->finish(), $viewport->height, $request->title, $legend, array_values(array_unique($missing)));
    }

    /**
     * The places the block gives with their coordinates, by name: `point: Palos (37.22, -6.90)` then `arrow: Palos, …`
     * means the same Palos, which the atlas does not know (models commonly write them so). The first
     * coordinates given for a name win, wherever they are in the block.
     *
     * @return array<string, PlaceRef>
     */
    private function declared(MapRequest $request): array
    {
        $declared = [];
        $refs = array_merge($request->frame ?? [], ...array_map(static fn (Annotation $annotation): array => $annotation->places, $request->annotations));
        foreach ($refs as $ref) {
            $key = Gazetteer::normalize($ref->name);
            if ($ref->hasCoordinates() && '' !== $key) {
                $declared[$key] ??= $ref;
            }
        }

        return $declared;
    }

    /**
     * A name written alone takes the coordinates the block gave it elsewhere; the words of this mention stay its label.
     *
     * @param array<string, PlaceRef> $declared
     */
    private function known(PlaceRef $ref, array $declared): PlaceRef
    {
        $given = $ref->hasCoordinates() ? null : $declared[Gazetteer::normalize($ref->name)] ?? null;

        return null === $given ? $ref : new PlaceRef($ref->name, $given->latitude, $given->longitude);
    }

    /**
     * @param array{float, float, float, float}|null $box what must be seen, null for the world
     */
    private function viewport(?array $box): Viewport
    {
        if (null === $box) {
            return Viewport::around(self::WORLD, true);
        }
        [$minLon, $minLat, $maxLon, $maxLat] = $box;
        // A margin around what must be seen, and never closer than a few degrees: there are no streets.
        $padLon = max(($maxLon - $minLon) * 0.12, max(0.0, 3.0 - ($maxLon - $minLon)) / 2);
        $padLat = max(($maxLat - $minLat) * 0.12, max(0.0, 2.0 - ($maxLat - $minLat)) / 2);
        $minLon -= $padLon;
        $maxLon += $padLon;
        $minLat = max(-85.0, $minLat - $padLat);
        $maxLat = min(85.0, $maxLat + $padLat);
        if ($maxLon - $minLon > 150) {
            return Viewport::around([-180.0, min(self::WORLD[1], $minLat), 180.0, max(self::WORLD[3], $maxLat)], true);
        }

        return Viewport::around([max(-180.0, $minLon), $minLat, min(180.0, $maxLon), $maxLat]);
    }

    /**
     * Sea, land, provinces, lakes, rivers, borders.
     *
     * Provinces only inside the countries in focus (else the country filling half the map): every border of a
     * continent would clutter the map and weigh hundreds of kilobytes.
     *
     * @param list<string> $focus country codes
     *
     * @return list<array{Feature, string}> the countries drawn, with their path id (for their names)
     */
    private function background(SvgMap $svg, OpenAtlas $atlas, Viewport $viewport, Scale $scale, array $focus): array
    {
        $svg->ground(\sprintf('<rect width="%d" height="%d" fill="%s"/>', Viewport::WIDTH, $viewport->height, self::SEA));

        $layer = $atlas->layer(Layer::Countries, $scale);
        $countries = [];
        $uses = '';
        foreach ($layer->features as $id => $feature) {
            $d = $this->polygon($layer, $id, $viewport);
            if ('' === $d) {
                continue;
            }
            $ref = $svg->define($d);
            $countries[] = [$feature, $ref];
            $uses .= \sprintf('<use href="#%s"/>', $ref);
        }
        $svg->add(\sprintf('<g fill="%s">%s</g>', self::LAND, $uses));

        if ([] === $focus) {
            foreach ($countries as [$feature]) {
                [$minX, , $maxX] = $this->pixelBox($viewport, Gazetteer::mainBox($feature));
                if (\is_string($feature['c'] ?? null) && $maxX - $minX > Viewport::WIDTH * 0.4) {
                    $focus[] = $feature['c'];
                }
            }
        }
        if (Scale::Large === $scale && $viewport->longitudes() <= 25 && [] !== $focus) {
            $provinces = $atlas->layer(Layer::Provinces);
            $paths = '';
            foreach ($provinces->features as $id => $feature) {
                if (\in_array($feature['c'] ?? null, $focus, true)) {
                    $paths .= $this->path($this->polygon($provinces, $id, $viewport, tolerance: 1.0));
                }
            }
            $svg->add(\sprintf('<g fill="none" stroke="%s" stroke-width="0.6" stroke-dasharray="2 2">%s</g>', self::PROVINCE, $paths));
        }

        $lakes = $atlas->layer(Layer::Lakes, $scale);
        $paths = '';
        foreach ($lakes->features as $id => $feature) {
            $paths .= $this->path($this->polygon($lakes, $id, $viewport, 4.0));
        }
        $svg->add(\sprintf('<g fill="%s" stroke="%s" stroke-width="0.5">%s</g>', self::SEA, self::WATER, $paths));

        $rivers = $atlas->layer(Layer::Rivers, $scale);
        $maxRank = Scale::Large !== $scale ? 99 : ($viewport->longitudes() <= 8 ? 9 : 7);
        $byWidth = [];
        foreach ($rivers->features as $id => $feature) {
            $rank = $feature['r'];
            if ($rank > $maxRank) {
                continue;
            }
            $width = $rank <= 3 ? '1.4' : ($rank <= 6 ? '1' : '0.7');
            $byWidth[$width] = ($byWidth[$width] ?? '').$this->path($this->line($rivers, $id, $viewport));
        }
        foreach ($byWidth as $width => $paths) {
            $svg->add(\sprintf('<g fill="none" stroke="%s" stroke-width="%s" stroke-linejoin="round" stroke-linecap="round">%s</g>', self::WATER, $width, $paths));
        }

        $svg->add(\sprintf('<g fill="none" stroke="%s" stroke-width="0.8" stroke-linejoin="round">%s</g>', self::BORDER, $uses));

        return $countries;
    }

    /**
     * Highlighted places, areas, lines and arrows, then the numbered points; their legend in the same order.
     *
     * @param list<array{Annotation, list<Place>}> $resolved
     *
     * @return list<LegendEntry>
     */
    private function annotations(SvgMap $svg, OpenAtlas $atlas, Viewport $viewport, Labels $labels, array $resolved): array
    {
        $legend = [];
        $colour = 0;
        $points = [];
        // Highlights under areas, under lines: the thinner on top. Highlighted rivers go above every highlighted
        // country, so that a river through a highlighted country keeps its colour.
        $raised = '';
        $order = [AnnotationKind::Highlight, AnnotationKind::Area, AnnotationKind::Line, AnnotationKind::Arrow];
        foreach ($order as $kind) {
            if (AnnotationKind::Area === $kind) {
                $svg->add($raised);
            }
            foreach ($resolved as [$annotation, $places]) {
                if ($annotation->kind !== $kind) {
                    continue;
                }
                $color = self::COLORS[$colour++ % \count(self::COLORS)];
                if (AnnotationKind::Highlight === $kind) {
                    [$under, $over, $above] = $this->highlight($atlas, $viewport, $places, $color);
                    $svg->under($under);
                    $raised .= $above;
                }
                $svg->add(match ($kind) {
                    AnnotationKind::Highlight => $over,
                    AnnotationKind::Area => \sprintf('<path d="%s" fill="%s" fill-opacity="0.25" stroke="%2$s" stroke-width="2" stroke-dasharray="6 4" stroke-linejoin="round"/>', $this->through($viewport, $places, true), $color),
                    default => \sprintf(
                        '<path d="%s" fill="none" stroke="%s" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"%s/>',
                        $this->through($viewport, $places, false),
                        $color,
                        AnnotationKind::Arrow === $kind ? ' marker-end="url(#'.$svg->arrowhead($color).')"' : '',
                    ),
                });
                $legend[] = new LegendEntry($kind, $annotation->label ?? implode(', ', array_map(static fn (Place $place): string => $place->name, $places)), color: $color);
            }
        }

        $number = 0;
        foreach ($resolved as [$annotation, $places]) {
            if (AnnotationKind::Point !== $annotation->kind) {
                continue;
            }
            [$x, $y] = $viewport->project($places[0]->longitude, $places[0]->latitude);
            ++$number;
            $points[] = \sprintf(
                '<circle cx="%s" cy="%s" r="10" fill="%s" stroke="#fff" stroke-width="2"/><text x="%1$s" y="%2$s" dy="0.35em" text-anchor="middle" font-size="12" font-weight="700" fill="#fff">%d</text>',
                self::n($x), self::n($y), self::POINT, $number,
            );
            $labels->reserve($x - 11, $y - 11, $x + 11, $y + 11);
            $legend[] = new LegendEntry(AnnotationKind::Point, $places[0]->name, $annotation->label, $number, self::POINT);
        }
        // Points last, above everything, names included: drawn by finish().
        $svg->top(implode('', $points));

        return $legend;
    }

    /**
     * @param list<Place> $places
     *
     * @return array{string, string, string} what goes under the land (seas: their shapes in the atlas are rough, made
     *                                       for placing a name, and cross the coasts), above it, and above every
     *                                       highlighted shape (rivers, places without a shape)
     */
    private function highlight(OpenAtlas $atlas, Viewport $viewport, array $places, string $color): array
    {
        $seas = '';
        $fills = '';
        $lines = '';
        $dots = '';
        $drawn = [];
        foreach ($places as $place) {
            if ([] === $place->features) {
                [$x, $y] = $viewport->project($place->longitude, $place->latitude);
                $dots .= \sprintf('<circle cx="%s" cy="%s" r="6"/>', self::n($x), self::n($y));
                continue;
            }
            foreach ($place->features as [$layer, $id]) {
                // The same country twice in a line is drawn once.
                if (isset($drawn[$layer->value][$id])) {
                    continue;
                }
                $drawn[$layer->value][$id] = true;
                if (Geometry::Line === $layer->geometry()) {
                    $lines .= $this->path($this->line($atlas->layer($layer), $id, $viewport, true));
                } elseif (Layer::Marine === $layer) {
                    $seas .= $this->path($this->polygon($atlas->layer($layer), $id, $viewport));
                } else {
                    $fills .= $this->path($this->polygon($atlas->layer($layer), $id, $viewport, 0.0, true));
                }
            }
        }

        return [
            '' === $seas ? '' : \sprintf('<g fill="%s" fill-opacity="0.5">%s</g>', $color, $seas),
            \sprintf('<g fill="%s" fill-opacity="0.45" stroke="%1$s" stroke-width="1.5" stroke-linejoin="round">%s</g>', $color, $fills),
            ('' === $lines ? '' : \sprintf('<g fill="none" stroke="%s" stroke-width="3.5" stroke-linejoin="round" stroke-linecap="round">%s</g>', $color, $lines))
            .('' === $dots ? '' : \sprintf('<g fill="%s" stroke="#fff" stroke-width="1.5">%s</g>', $color, $dots)),
        ];
    }

    /**
     * Names of the background, the most important first: countries, oceans and seas, capitals, ranges and deserts,
     * other cities, peaks.
     *
     * @param list<array{Feature, string}> $countries
     */
    private function names(SvgMap $svg, OpenAtlas $atlas, Viewport $viewport, Labels $labels, array $countries, string $language): void
    {
        $span = $viewport->longitudes();

        usort($countries, static fn (array $a, array $b): int => $a[0]['r'] <=> $b[0]['r']);
        foreach ($countries as [$feature]) {
            $name = $this->name($feature, $language);
            if (null === $name || !isset($feature['l'])) {
                continue;
            }
            [$minX, , $maxX] = $this->pixelBox($viewport, Gazetteer::mainBox($feature));
            $wide = $maxX - $minX > Viewport::WIDTH * 0.5;
            $size = $wide ? 15.0 : 11.5;
            $spacing = $wide ? 2.0 : 0.6;
            $text = mb_strtoupper($name);
            [$x, $y] = $viewport->project($feature['l'][0], $feature['l'][1]);
            $box = Labels::box($text, $x, $y, $size, spacing: $spacing);
            // A name wider than its country would cover its neighbours.
            if ($box[2] - $box[0] > ($maxX - $minX) * 1.1 || !$labels->take($box)) {
                continue;
            }
            $svg->label($text, $x, $y, $size, '#6b604f', spacing: $spacing, weight: 600);
        }

        $maxRank = match (true) {
            $span > 120 => 1,
            $span > 30 => 2,
            $span > 12 => 4,
            default => 6,
        };
        foreach ($this->ranked($atlas->layer(Layer::Marine), $viewport, $maxRank) as [$feature, [$x, $y]]) {
            $name = $this->name($feature, $language);
            if (null === $name) {
                continue;
            }
            $ocean = 'ocean' === ($feature['k'] ?? null);
            $size = $ocean ? 14.0 : 11.5;
            $spacing = $ocean ? 3.0 : 0.5;
            if ($labels->take(Labels::box($name, $x, $y, $size, spacing: $spacing))) {
                $svg->label($name, $x, $y, $size, '#3d6f99', italic: true, spacing: $spacing);
            }
        }

        $cities = $this->cities($atlas, $viewport, $span);
        $capitals = array_filter($cities, static fn (array $city): bool => true === ($city[0]['cap'] ?? false));
        $placed = $this->placeCities($svg, $viewport, $labels, $capitals, $language, 0);

        $landforms = array_filter(
            $this->ranked($atlas->layer(Layer::Landforms), $viewport, $maxRank),
            static fn (array $landform): bool => \in_array($landform[0]['k'] ?? null, ['Range/mtn', 'Desert'], true),
        );
        foreach ($landforms as [$feature, [$x, $y]]) {
            $name = $this->name($feature, $language);
            if (null === $name) {
                continue;
            }
            $text = mb_strtoupper($name);
            if ($labels->take(Labels::box($text, $x, $y, 10.5, spacing: 1.5))) {
                $svg->label($text, $x, $y, 10.5, '#8a6440', italic: true, spacing: 1.5);
            }
        }

        $others = array_filter($cities, static fn (array $city): bool => true !== ($city[0]['cap'] ?? false));
        $this->placeCities($svg, $viewport, $labels, $others, $language, $placed);

        if (Scale::Large === Scale::forSpan($span) && $span <= 15) {
            $peaks = 0;
            foreach ($this->ranked($atlas->layer(Layer::Peaks), $viewport, $span <= 6 ? 7 : 5) as [$feature, [$x, $y]]) {
                $name = $this->name($feature, $language);
                if (null === $name || 'mountain' !== ($feature['k'] ?? null) || $peaks >= 6) {
                    continue;
                }
                $box = Labels::box($name, $x + 7, $y + 4, 11.0, 'start');
                if (!$labels->take([$x - 5, min($box[1], $y - 5), $box[2], max($box[3], $y + 4)])) {
                    continue;
                }
                ++$peaks;
                $svg->add(\sprintf('<path d="M%s %sl-4.5 7.5h9z" fill="#8a6440"/>', self::n($x), self::n($y - 4.5)));
                $svg->label($name, $x + 7, $y + 4, 11.0, self::INK, anchor: 'start');
            }
        }
    }

    /**
     * The cities worth naming at this zoom, the most important first, with where they are on the map.
     *
     * @return list<array{Feature, array{float, float}}>
     */
    private function cities(OpenAtlas $atlas, Viewport $viewport, float $span): array
    {
        $maxRank = match (true) {
            $span > 120 => 1,
            $span > 30 => 3,
            $span > 12 => 5,
            $span > 5 => 7,
            default => 9,
        };
        $cities = $this->ranked($atlas->layer(Layer::Cities), $viewport, $maxRank);
        usort($cities, static fn (array $a, array $b): int => [$a[0]['r'], -($a[0]['pop'] ?? 0)] <=> [$b[0]['r'], -($b[0]['pop'] ?? 0)]);

        return $cities;
    }

    /**
     * A dot and a name for each city that finds room (on its right, else its left), 14 at most on the map.
     *
     * @param array<array{Feature, array{float, float}}> $cities
     *
     * @return int how many cities the map names now
     */
    private function placeCities(SvgMap $svg, Viewport $viewport, Labels $labels, array $cities, string $language, int $placed): int
    {
        foreach ($cities as [$city, [$x, $y]]) {
            if ($placed >= 14) {
                break;
            }
            $name = $this->name($city, $language);
            if (null === $name) {
                continue;
            }
            $capital = true === ($city['cap'] ?? false);
            foreach ([['start', $x + 6], ['end', $x - 6]] as [$anchor, $textX]) {
                $box = Labels::box($name, $textX, $y + 4, 11.5, $anchor);
                $union = [min($box[0], $x - 4), min($box[1], $y - 4), max($box[2], $x + 4), max($box[3], $y + 4)];
                if ($labels->take($union)) {
                    $svg->add(\sprintf(
                        '<circle cx="%s" cy="%s" r="%s" fill="%s"%s/>',
                        self::n($x), self::n($y), $capital ? '3.5' : '2.6', self::INK, $capital ? ' stroke="#fff" stroke-width="1.2"' : '',
                    ));
                    $svg->label($name, $textX, $y + 4, 11.5, self::INK, anchor: $anchor, weight: $capital ? 600 : 400);
                    ++$placed;
                    break;
                }
            }
        }

        return $placed;
    }

    /**
     * Features of a layer with a rank up to $maxRank whose label point (or position) is on the map, the most important
     * first, with that point in pixels.
     *
     * @return list<array{Feature, array{float, float}}>
     */
    private function ranked(AtlasLayer $layer, Viewport $viewport, int $maxRank): array
    {
        $ranked = [];
        foreach ($layer->features as $feature) {
            $at = $feature['l'] ?? $feature['a'] ?? null;
            if ($feature['r'] <= $maxRank && null !== $at && $viewport->touches([$at[0], $at[1], $at[0], $at[1]])) {
                $ranked[] = [$feature, $viewport->project($at[0], $at[1])];
            }
        }
        usort($ranked, static fn (array $a, array $b): int => $a[0]['r'] <=> $b[0]['r']);

        return $ranked;
    }

    /**
     * The SVG path of a polygon feature, its parts outside the map skipped, cut to the image.
     *
     * @param float $minArea rings smaller than this many square pixels are dropped (lakes: a dot says nothing)
     * @param bool  $exact   the whole feature, even if the layer is drawn at a coarser scale (a highlight)
     */
    private function polygon(AtlasLayer $layer, int $id, Viewport $viewport, float $minArea = 0.0, bool $exact = false, float $tolerance = self::TOLERANCE): string
    {
        $feature = $layer->features[$id];
        if (!isset($feature['b']) || !$viewport->touches($feature['b'])) {
            return '';
        }
        $boxes = $feature['parts'] ?? [];
        $d = '';
        foreach ($layer->shapes($id) as $i => $rings) {
            if (isset($boxes[$i]) && !$viewport->touches($boxes[$i])) {
                continue;
            }
            foreach ($rings as $ring) {
                $pixels = Geo::simplify($viewport->projectRing($ring), $exact ? $tolerance / 2 : $tolerance);
                $pixels = Geo::clipRing($pixels, -4.0, -4.0, Viewport::WIDTH + 4.0, $viewport->height + 4.0);
                if (\count($pixels) < 6 || ($minArea > 0 && Geo::area($pixels) < $minArea)) {
                    continue;
                }
                $d .= $this->ring($pixels, true);
            }
        }

        return $d;
    }

    private function line(AtlasLayer $layer, int $id, Viewport $viewport, bool $exact = false): string
    {
        $feature = $layer->features[$id];
        if (!isset($feature['b']) || !$viewport->touches($feature['b'])) {
            return '';
        }
        $d = '';
        foreach ($layer->shapes($id) as $rings) {
            foreach ($rings as $ring) {
                $pixels = Geo::simplify($viewport->projectRing($ring), $exact ? self::TOLERANCE / 2 : self::TOLERANCE);
                foreach (Geo::clipLine($pixels, -4.0, -4.0, Viewport::WIDTH + 4.0, $viewport->height + 4.0) as $run) {
                    $d .= $this->ring($run, false);
                }
            }
        }

        return $d;
    }

    /**
     * @param list<Place> $places
     */
    private function through(Viewport $viewport, array $places, bool $closed): string
    {
        $pixels = [];
        foreach ($places as $place) {
            [$x, $y] = $viewport->project($place->longitude, $place->latitude);
            $pixels[] = $x;
            $pixels[] = $y;
        }

        return $this->ring($pixels, $closed);
    }

    /**
     * The codes of the countries a place lies in, when it is a country or a province.
     *
     * @return list<string>
     */
    private function countriesOf(OpenAtlas $atlas, Place $place): array
    {
        $codes = [];
        foreach ($place->features as [$layer, $id]) {
            $code = \in_array($layer, [Layer::Countries, Layer::Provinces], true) ? ($atlas->layer($layer)->features[$id]['c'] ?? null) : null;
            if (\is_string($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @param list<float> $box min lon, min lat, max lon, max lat
     *
     * @return array{float, float, float, float} in pixels
     */
    private function pixelBox(Viewport $viewport, array $box): array
    {
        [$x0, $y0] = $viewport->project($box[0], $box[3]);
        [$x1, $y1] = $viewport->project($box[2], $box[1]);

        return [$x0, $y0, $x1, $y1];
    }

    private function path(string $d): string
    {
        return '' === $d ? '' : '<path d="'.$d.'"/>';
    }

    /**
     * Relative moves from the first point (shorter than absolute ones), rounded to a tenth of a pixel without drift:
     * each move is the difference between two rounded points.
     *
     * @param list<float> $pixels
     */
    private function ring(array $pixels, bool $closed): string
    {
        $x = round($pixels[0], 1);
        $y = round($pixels[1], 1);
        $d = 'M'.self::n($x).' '.self::n($y).'l';
        $moves = '';
        for ($i = 2, $n = \count($pixels); $i < $n; $i += 2) {
            $nextX = round($pixels[$i], 1);
            $nextY = round($pixels[$i + 1], 1);
            if ($nextX === $x && $nextY === $y) {
                continue;
            }
            foreach ([$nextX - $x, $nextY - $y] as $delta) {
                $text = self::n($delta);
                // A minus sign separates numbers by itself.
                $moves .= ('' === $moves || str_starts_with($text, '-') ? '' : ' ').$text;
            }
            $x = $nextX;
            $y = $nextY;
        }

        return $d.$moves.($closed ? 'z' : '');
    }

    /**
     * @param Feature $feature
     */
    private function name(array $feature, string $language): ?string
    {
        return $feature['n'][$language] ?? $feature['n']['en'] ?? $feature['n']['local'] ?? null;
    }

    /**
     * @param array{float, float, float, float}|null $box
     * @param array{float, float, float, float}      $other
     *
     * @return array{float, float, float, float}
     */
    private function union(?array $box, array $other): array
    {
        return null === $box ? $other : [min($box[0], $other[0]), min($box[1], $other[1]), max($box[2], $other[2]), max($box[3], $other[3])];
    }

    /** A pixel coordinate as written in the SVG: a tenth of a pixel is enough, "0.5" as ".5". */
    public static function n(float $value): string
    {
        $text = (string) round($value, 1);
        if ('-0' === $text) {
            return '0';
        }

        return preg_replace('/^(-?)0\./', '$1.', $text) ?? $text;
    }
}
