<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * A ```scene block as the model wrote it (docs/rendering.md): a title, then one
 * object per line, `shape: name | option value | option value…`, shapes and options in English whatever the language,
 * `-` for an object without a label.
 *
 *     title: The Earth and the Moon (distances reduced)
 *     sphere: Earth | size 2 | color royalblue | tilt 23 | spin 4
 *     sphere: Moon | size 0.5 | color lightgray | orbit Earth 6 | period 12
 *     box: Piston | size 1, 0.8, 1 | at 0, 3 + sin(t), 0
 *     sphere: Ball | size 0.3 | on Shaft | at 0.9 * sin(t), 2, 0
 *     sphere: Flash | size 0.5 | at 0, 4, 0 | glow | during 2, 2.5, 6
 *
 * Anything else (an unknown shape or option, a value of the wrong kind, an orbit around nobody, too many objects)
 * makes the block unreadable: the page shows its code, so the mistake is seen, never half-drawn; problems() says why,
 * for the model (Chat\Guard\UndrawableScenes), every line at fault at once: told only of the first, the model fixed
 * that one and kept the others (a pyramid of four invented shapes). An option a shape has no use for (`sides` on a
 * sphere) is ignored.
 *
 * Text from the model: read with preg_*, never u() (see AGENTS.md, "Symfony conventions").
 */
final readonly class SceneRequest implements \JsonSerializable
{
    public const int MAX_BYTES = 16_384;

    public const int MAX_OBJECTS = 80;

    /** A tube's points: a curve, not a mesh. */
    public const int MAX_TUBE_POINTS = 50;

    public const int MAX_NAME = 80;

    /**
     * The largest number written as such (a size, a radius, a point): unbounded, 1 followed by 400 zeros became INF,
     * which JSON cannot carry, and the scene never drew.
     */
    public const float MAX_NUMBER = 10_000.0;

    public const array OPTIONS = ['at', 'size', 'sides', 'color', 'opacity', 'rotate', 'tilt', 'orbit', 'plane', 'period', 'spin', 'ring', 'glow', 'from', 'to', 'through', 'on', 'during'];

    /** The shortest `during` repetition, in seconds: more than three flashes a second can trigger a seizure (WCAG 2.3.1). */
    public const float MIN_REPETITION = 0.34;

    /** The planes an orbit may turn in. */
    public const array PLANES = ['xz', 'xy', 'yz'];

    /**
     * @param list<SceneObject> $objects
     */
    public function __construct(
        public ?string $title,
        public array $objects,
        public bool $animated,
    ) {
    }

    public static function parse(string $code): ?self
    {
        $read = self::read($code);

        return $read instanceof self ? $read : null;
    }

    /**
     * Why the block is unreadable, every line at fault in order, none if it is readable (UndrawableScenes tells the
     * model). A fault of the whole block (too many objects, nothing to draw, a loop) is only looked for once every line
     * reads.
     *
     * @return list<SceneProblem>
     */
    public static function problems(string $code): array
    {
        $read = self::read($code);

        return $read instanceof self ? [] : $read;
    }

    /**
     * The labels shown under the scene, in order, once each (a methane's four "H" are one entry).
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (SceneObject $object): ?string => $object->name, $this->objects))));
    }

    /** @return array{title: string|null, objects: list<SceneObject>, animated: bool} */
    public function jsonSerialize(): array
    {
        return ['title' => $this->title, 'objects' => $this->objects, 'animated' => $this->animated];
    }

    /** @return self|non-empty-list<SceneProblem> */
    private static function read(string $code): self|array
    {
        if (\strlen($code) > self::MAX_BYTES) {
            return [new SceneProblem(SceneFault::TooLong)];
        }

        $problems = [];
        // Labels of the lines at fault: an orbit or a carrier naming one of them is not a second mistake
        $faultyNames = [];

        $title = null;
        /** @var list<array{object: SceneObject, orbit: string|null, on: string|null, line: string}> $lines */
        $lines = [];
        $animated = false;
        foreach (preg_split('/\r\n|\r|\n/', $code) ?: [] as $line) {
            // A list marker is tolerated: models like lists.
            $line = trim(preg_replace('/^\s*[-*]\s+/u', '', $line) ?? $line);
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^([a-z]+)\s*:\s*(.*)$/iu', $line, $match)) {
                $problems[] = new SceneProblem(SceneFault::NoKey, $line);
                continue;
            }
            $key = strtolower($match[1]);
            if ('title' === $key) {
                $title = '' === trim($match[2]) ? null : trim($match[2]);
                continue;
            }
            $shape = SceneShape::tryFrom($key);
            $read = null === $shape ? self::unknownShape($match[2]) : self::object($shape, $match[2]);
            if ($read instanceof SceneFault) {
                $problems[] = new SceneProblem($read, $line);
                $faultyNames[mb_strtolower(trim(explode('|', $match[2])[0]))] = true;
                // `Piston: box: piston`: other lines may name it by the word before the shape
                $faultyNames[mb_strtolower($match[1])] = true;
                continue;
            }
            [$object, $orbit, $on, $moves] = $read;
            $animated = $animated || $moves;
            $lines[] = ['object' => $object, 'orbit' => $orbit, 'on' => $on, 'line' => $line];
        }

        if ([] === $problems && [] === $lines) {
            return [new SceneProblem(SceneFault::Nothing)];
        }
        if ([] === $problems && \count($lines) > self::MAX_OBJECTS) {
            return [new SceneProblem(SceneFault::TooManyObjects)];
        }

        // An orbit and a carrier name an object of the scene, wherever it is written; the first of that name
        $indexes = [];
        foreach ($lines as $index => $entry) {
            $name = null === $entry['object']->name ? null : mb_strtolower($entry['object']->name);
            if (null !== $name && !isset($indexes[$name])) {
                $indexes[$name] = $index;
            }
        }
        $objects = [];
        foreach ($lines as $index => $entry) {
            $object = $entry['object'];
            if (null !== $entry['orbit']) {
                $around = self::named($entry['orbit'], $index, $indexes, $faultyNames);
                if (false === $around) {
                    $problems[] = new SceneProblem(SceneFault::UnknownName, $entry['line']);
                    continue;
                }
                $object = null === $around ? $object : $object->withOrbit($around);
            }
            if (null !== $entry['on']) {
                $carrier = self::named($entry['on'], $index, $indexes, $faultyNames);
                if (false === $carrier) {
                    $problems[] = new SceneProblem(SceneFault::UnknownName, $entry['line']);
                    continue;
                }
                $object = null === $carrier ? $object : $object->withCarrier($carrier);
            }
            $objects[] = $object;
        }
        if ([] !== $problems) {
            return $problems;
        }
        if (self::circular($objects)) {
            return [new SceneProblem(SceneFault::UnknownName)];
        }

        return new self($title, $objects, $animated);
    }

    /**
     * Why a line's first word is no shape: told "unknown shape" when it had written `Piston: box: piston`, the model
     * translated nothing and kept its label first; it needs to hear that the shape comes first.
     */
    private static function unknownShape(string $rest): SceneFault
    {
        return 1 === preg_match('/^\s*([a-z]+)\s*:/i', $rest, $match) && null !== SceneShape::tryFrom(strtolower($match[1]))
            ? SceneFault::NameBeforeShape
            : SceneFault::UnknownShape;
    }

    /**
     * The object a name points to: its index, null if it names a line at fault (already said), false if the scene has
     * no such object or it names itself.
     *
     * @param array<string, int>  $indexes
     * @param array<string, true> $faultyNames
     */
    private static function named(string $name, int $index, array $indexes, array $faultyNames): int|false|null
    {
        // Cut as the object's own label is (object()): a long name is still the same name.
        $key = mb_strtolower(mb_substr($name, 0, self::MAX_NAME));
        $found = $indexes[$key] ?? null;
        if (null !== $found) {
            return $found === $index ? false : $found;
        }

        return isset($faultyNames[$key]) ? null : false;
    }

    /**
     * One object: its label, then its options.
     *
     * @return array{SceneObject, string|null, string|null, bool}|SceneFault the object, the name it orbits, the name
     *                                                                       that carries it, whether it moves
     */
    private static function object(SceneShape $shape, string $rest): array|SceneFault
    {
        $parts = array_map(trim(...), explode('|', $rest));
        $name = array_shift($parts);
        $name = '' === $name || '-' === $name ? null : mb_substr($name, 0, self::MAX_NAME);
        /** @var array{at?: list<string>, rotate?: list<string>, from?: list<string>, to?: list<string>, size?: list<string>, sides?: int, color?: string, opacity?: string, tilt?: float, period?: float, spin?: float, radius?: float, plane?: string, ring?: non-empty-list<float>, glow?: bool, through?: list<list<float>>, during?: list<float>} $values */
        $values = [];
        $through = [];
        $orbit = null;
        $on = null;
        $moves = false;

        foreach ($parts as $part) {
            if ('' === $part) {
                continue;
            }
            if (1 !== preg_match('/^([a-z]+)\b\s*(.*)$/i', $part, $match)) {
                return SceneFault::BadValue;
            }
            $option = strtolower($match[1]);
            $value = trim($match[2]);
            if (!\in_array($option, self::OPTIONS, true)) {
                return SceneFault::UnknownOption;
            }
            switch ($option) {
                case 'at':
                case 'rotate':
                case 'from':
                case 'to':
                    $vector = self::vector($value);
                    if (null === $vector) {
                        return SceneFault::BadValue;
                    }
                    [$values[$option], $time] = $vector;
                    $moves = $moves || $time;
                    break;
                case 'size':
                    $sizes = self::formulas($value);
                    if (null === $sizes || ([] !== $shape->sizes() && !\in_array(\count($sizes[0]), $shape->sizes(), true))) {
                        return SceneFault::BadValue;
                    }
                    [$values['size'], $time] = $sizes;
                    // A tube's radius is in its geometry, too heavy to build again at every frame
                    if (($time && SceneShape::Tube === $shape) || array_any($values['size'], self::isNothing(...))) {
                        return SceneFault::BadValue;
                    }
                    $moves = $moves || $time;
                    break;
                case 'sides':
                    if (1 !== preg_match('/^\d+$/', $value) || (int) $value < 3 || (int) $value > 64) {
                        return SceneFault::BadValue;
                    }
                    $values['sides'] = (int) $value;
                    break;
                case 'color':
                    if (1 !== preg_match('/^(#[0-9a-f]{3}|#[0-9a-f]{6}|[a-z]+)$/i', $value)) {
                        return SceneFault::BadValue;
                    }
                    $values['color'] = strtolower($value);
                    break;
                case 'opacity':
                    $reading = Formula::read($value);
                    if (!$reading instanceof FormulaReading || (is_numeric($value) && ((float) $value < 0 || (float) $value > 1))) {
                        return SceneFault::BadValue;
                    }
                    $values['opacity'] = $value;
                    $moves = $moves || $reading->dependsOnTime;
                    break;
                case 'during':
                    $numbers = self::numbers($value);
                    if (null === $numbers || !self::isWindow($numbers)) {
                        return SceneFault::BadValue;
                    }
                    $values['during'] = $numbers;
                    $moves = true;
                    break;
                case 'tilt':
                case 'period':
                case 'spin':
                    $number = self::number($value);
                    if (null === $number || ('tilt' !== $option && 0.0 === $number)) {
                        return SceneFault::BadValue;
                    }
                    $values[$option] = $number;
                    $moves = $moves || 'spin' === $option;
                    break;
                case 'orbit':
                    // The name may hold spaces: the radius is the last word
                    if (1 !== preg_match('/^(.+?)\s+(\d+(?:\.\d+)?)$/u', $value, $orbitMatch) || 0.0 === ($radius = self::number($orbitMatch[2]) ?? 0.0)) {
                        return SceneFault::BadValue;
                    }
                    $orbit = trim($orbitMatch[1]);
                    $values['radius'] = $radius;
                    break;
                case 'on':
                    if ('' === $value) {
                        return SceneFault::BadValue;
                    }
                    $on = $value;
                    break;
                case 'plane':
                    if (!\in_array(strtolower($value), self::PLANES, true)) {
                        return SceneFault::BadValue;
                    }
                    $values['plane'] = strtolower($value);
                    break;
                case 'ring':
                    $numbers = self::numbers($value);
                    if (null === $numbers || 2 !== \count($numbers) || min($numbers) <= 0) {
                        return SceneFault::BadValue;
                    }
                    $values['ring'] = $numbers;
                    break;
                case 'glow':
                    $values['glow'] = true;
                    break;
                case 'through':
                    $points = [];
                    foreach (explode(';', $value) as $point) {
                        $numbers = self::numbers($point);
                        if (null === $numbers || 3 !== \count($numbers)) {
                            return SceneFault::BadValue;
                        }
                        $points[] = $numbers;
                    }
                    if (\count($points) > self::MAX_TUBE_POINTS) {
                        return SceneFault::BadValue;
                    }
                    $through = $points;
                    $values['through'] = $points;
                    break;
            }
        }

        // A carried object turns with its carrier: what turns around is the carrier
        if (null !== $on && null !== $orbit) {
            return SceneFault::CarriedOrbit;
        }
        if (SceneShape::Sphere === $shape && self::hidesRing($values['ring'] ?? null, $values['size'] ?? ['1'], $values['opacity'] ?? '1')) {
            return SceneFault::HiddenRing;
        }
        $hasPeriod = isset($values['period']) && null !== $orbit;
        if ($shape->isSegment() && (!isset($values['from']) || !isset($values['to']))) {
            return SceneFault::MissingPoints;
        }
        if (SceneShape::Tube === $shape && \count($through) < 2) {
            return SceneFault::MissingPoints;
        }

        return [new SceneObject($shape, $name, ...$values), $orbit, $on, $moves || $hasPeriod];
    }

    /**
     * Whether a size draws nothing, ever: a constant that is not a number above 0 (0, 1-1, 1/0).
     */
    private static function isNothing(string $size): bool
    {
        $value = Formula::read($size)?->value;

        return null !== $value && (!is_finite($value) || $value <= 0);
    }

    /**
     * Whether a sphere swallows its own ring: a real answer wrote Saturn's ring as a second sphere, as large as the
     * ring, and only a grey ball showed. A size or an opacity that moves may show it at times: left alone.
     *
     * @param non-empty-list<float>|null $ring
     * @param list<string>               $size one radius, or three (x, y, z)
     */
    private static function hidesRing(?array $ring, array $size, string $opacity): bool
    {
        if (null === $ring || !is_numeric($opacity) || (float) $opacity < 1 || !array_all($size, static fn (string $radius): bool => is_numeric($radius))) {
            return false;
        }

        // The ring lies flat in the sphere's xz plane: y, the height, hides nothing
        return max($ring) <= min((float) $size[0], (float) ($size[2] ?? $size[0]));
    }

    /**
     * Three formulas separated by commas (a comma inside parentheses belongs to the formula: max(a, b)).
     *
     * @return array{list<string>, bool}|null the formulas, whether one depends on the time
     */
    private static function vector(string $value): ?array
    {
        $vector = self::formulas($value);

        return null !== $vector && 3 === \count($vector[0]) ? $vector : null;
    }

    /**
     * Formulas separated by commas, as many as written.
     *
     * @return array{non-empty-list<string>, bool}|null the formulas, whether one depends on the time
     */
    private static function formulas(string $value): ?array
    {
        $formulas = [];
        $time = false;
        foreach (self::splitOutsideParentheses($value) as $part) {
            $reading = Formula::read($part);
            if (!$reading instanceof FormulaReading) {
                return null;
            }
            $formulas[] = trim($part);
            $time = $time || $reading->dependsOnTime;
        }

        return [$formulas, $time];
    }

    /**
     * The value cut at each comma outside parentheses, nested ones included (max(0, sin(t))).
     *
     * @return non-empty-list<string>
     */
    private static function splitOutsideParentheses(string $value): array
    {
        $parts = [''];
        $depth = 0;
        foreach (str_split($value) as $character) {
            if (',' === $character && 0 === $depth) {
                $parts[] = '';
                continue;
            }
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            $parts[\count($parts) - 1] .= $character;
        }

        return $parts;
    }

    /**
     * Whether the numbers of a `during` say when an object exists: start, end after it, then a repetition no shorter
     * than that window.
     *
     * @param non-empty-list<float> $numbers
     */
    private static function isWindow(array $numbers): bool
    {
        if (!\in_array(\count($numbers), [2, 3], true)) {
            return false;
        }
        [$start, $end] = $numbers;
        $repetition = $numbers[2] ?? null;

        return $start >= 0 && $end > $start && (null === $repetition || $repetition >= max(self::MIN_REPETITION, $end - $start));
    }

    /** @return non-empty-list<float>|null */
    private static function numbers(string $value): ?array
    {
        $numbers = [];
        foreach (explode(',', $value) as $part) {
            $number = self::number($part);
            if (null === $number) {
                return null;
            }
            $numbers[] = $number;
        }

        return $numbers;
    }

    private static function number(string $value): ?float
    {
        if (1 !== preg_match('/^\s*-?(\d+(\.\d+)?|\.\d+)\s*$/', $value)) {
            return null;
        }
        $number = (float) $value;

        return abs($number) <= self::MAX_NUMBER ? $number : null;
    }

    /**
     * Whether an orbit or a carrier leads back to itself (a turns around b, b is carried by a): it could never be placed.
     *
     * @param list<SceneObject> $objects
     */
    private static function circular(array $objects): bool
    {
        foreach (array_keys($objects) as $start) {
            $seen = [];
            // Each object hangs on one other at most: the one it orbits, or the one that carries it
            for ($index = $start; null !== ($objects[$index]->orbit ?? $objects[$index]->on); $index = $objects[$index]->orbit ?? $objects[$index]->on) {
                if (isset($seen[$index])) {
                    return true;
                }
                $seen[$index] = true;
            }
        }

        return false;
    }
}
