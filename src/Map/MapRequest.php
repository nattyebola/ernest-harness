<?php

declare(strict_types=1);

namespace App\Map;

/**
 * A ```map block as the model wrote it: one instruction per line, `key: value`, keys in
 * English whatever the language, places named or given as (latitude, longitude), an optional label after `|`.
 *
 *     title: The Rhône, from the Alps to the sea
 *     frame: France                     (a place, several, or "world"; else what the annotations cover)
 *     point: Lyon | where the Saône joins it
 *     point: Camargue (43.5, 4.6)
 *     line: Geneva, Lyon, Avignon, Arles | the Rhône
 *     arrow: Marseille, Lyon             (a line with an arrowhead: a journey, a migration)
 *     area: (45, 5), (46, 6), (44, 7) | an area drawn by its corners
 *     highlight: Switzerland, Rhône | countries, regions, seas, ranges, rivers coloured
 *
 * Anything else (an unknown key, a line without one, a coordinate out of range, too many annotations) makes the block
 * unreadable: the page shows its code, so the mistake is seen, never half-drawn; problem() says why, for the model
 * (Chat\Guard\UndrawableMaps).
 */
final readonly class MapRequest
{
    public const int MAX_BYTES = 16_384;

    public const int MAX_POINTS = 40;

    /** Lines, arrows, areas and highlights together: each gets a colour of its own. */
    public const int MAX_SHAPES = 12;

    public const int MAX_PLACES_PER_LINE = 100;

    /**
     * Places coloured by every highlight together: each is drawn at full resolution, so a hundred Russias would take
     * minutes and weigh megabytes in the page.
     */
    public const int MAX_HIGHLIGHTED = 30;

    /** Words meaning the whole world, in the languages the harness speaks. */
    private const array WORLD = ['world', 'monde'];

    /**
     * @param list<PlaceRef>|null $frame       null: what the annotations cover; [] the whole world
     * @param list<Annotation>    $annotations
     */
    public function __construct(
        public ?string $title,
        public ?array $frame,
        public array $annotations,
    ) {
    }

    public static function parse(string $code): ?self
    {
        $read = self::read($code);

        return $read instanceof self ? $read : null;
    }

    /**
     * Why the block is unreadable, every line at fault in order, none if it is readable (UndrawableMaps tells the
     * model; told only of the first, a model fixes that one and keeps the others). A fault of the whole block (too
     * many points, nothing to draw) is only looked for once every line reads.
     *
     * @return list<MapProblem>
     */
    public static function problems(string $code): array
    {
        $read = self::read($code);

        return $read instanceof self ? [] : $read;
    }

    /** @return self|non-empty-list<MapProblem> */
    private static function read(string $code): self|array
    {
        if (\strlen($code) > self::MAX_BYTES) {
            return [new MapProblem(MapFault::TooLong)];
        }

        $problems = [];

        $title = null;
        $frame = null;
        $annotations = [];
        foreach (preg_split('/\r\n|\r|\n/', $code) ?: [] as $line) {
            // A list marker is tolerated: models like lists.
            $line = trim(preg_replace('/^\s*[-*]\s+/u', '', $line) ?? $line);
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^([a-z]+)\s*:\s*(.*)$/iu', $line, $match)) {
                $problems[] = new MapProblem(MapFault::NoKey, $line);
                continue;
            }
            $key = strtolower($match[1]);
            $value = trim($match[2]);
            if ('' === $value) {
                $problems[] = new MapProblem(MapFault::Empty, $line);
                continue;
            }

            if ('title' === $key) {
                $title = $value;
                continue;
            }
            if ('frame' === $key) {
                if (\in_array(mb_strtolower($value), self::WORLD, true)) {
                    $frame = [];
                    continue;
                }
                $frame = self::places($value);
                if (null === $frame) {
                    $problems[] = new MapProblem(MapFault::UnreadablePlace, $line);
                    continue;
                }
                continue;
            }

            $kind = AnnotationKind::tryFrom($key);
            if (null === $kind) {
                $problems[] = new MapProblem(MapFault::UnknownKey, $line);
                continue;
            }
            [$list, $label] = self::labelled($value);
            // A point is one place: its commas belong to the name ("La Gomera, Canaries (28.10, -17.11)").
            $point = AnnotationKind::Point === $kind ? PlaceRef::parse($list) : null;
            $places = AnnotationKind::Point === $kind ? ($point instanceof PlaceRef ? [$point] : null) : self::places($list);
            if (null === $places) {
                $problems[] = new MapProblem(MapFault::UnreadablePlace, $line);
                continue;
            }
            if ([] === $places || \count($places) < $kind->minPlaces()) {
                $problems[] = new MapProblem(MapFault::TooFewPlaces, $line);
                continue;
            }
            if (\count($places) > self::MAX_PLACES_PER_LINE) {
                $problems[] = new MapProblem(MapFault::TooManyPlaces, $line);
                continue;
            }
            $annotations[] = new Annotation($kind, $places, $label);
        }

        $points = \count(array_filter($annotations, static fn (Annotation $a): bool => AnnotationKind::Point === $a->kind));
        $highlighted = array_sum(array_map(static fn (Annotation $a): int => AnnotationKind::Highlight === $a->kind ? \count($a->places) : 0, $annotations));
        if ([] !== $problems) {
            return $problems;
        }
        $fault = match (true) {
            [] === $annotations && null === $frame => MapFault::Nothing,
            $points > self::MAX_POINTS => MapFault::TooManyPoints,
            \count($annotations) - $points > self::MAX_SHAPES => MapFault::TooManyShapes,
            $highlighted > self::MAX_HIGHLIGHTED => MapFault::TooManyHighlighted,
            default => null,
        };

        return null === $fault ? new self($title, $frame, $annotations) : [new MapProblem($fault)];
    }

    /**
     * @return array{string, string|null} what comes before the first `|`, and the label after it
     */
    private static function labelled(string $value): array
    {
        $parts = explode('|', $value, 2);
        $label = trim($parts[1] ?? '');

        return [trim($parts[0]), '' === $label ? null : $label];
    }

    /**
     * A list of places separated by commas (a comma inside parentheses belongs to coordinates), or null if one of them
     * is unreadable.
     *
     * @return list<PlaceRef>|null
     */
    private static function places(string $list): ?array
    {
        $places = [];
        foreach (preg_split('/,(?![^()]*\))/u', $list) ?: [] as $item) {
            $place = PlaceRef::parse($item);
            if (!$place instanceof PlaceRef) {
                return null;
            }
            $places[] = $place;
        }

        return $places;
    }
}
