<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * One line of a ```scene block, read (SceneRequest): what the browser draws (assets/scene/scene.js), given as JSON.
 *
 * Positions, rotations, the ends of a segment, sizes and the opacity are formulas (Formula), computed by the browser at
 * every frame when they depend on the time; every other value is a plain number, checked here.
 */
final readonly class SceneObject implements \JsonSerializable
{
    /**
     * @param list<string>|null      $at      the centre, three formulas
     * @param list<string>           $size    as many formulas as the shape takes (SceneShape::sizes()), none for its default
     * @param string|null            $opacity a formula, kept between 0 and 1 by the browser
     * @param list<string>|null      $rotate  degrees around x, y, z, three formulas
     * @param int|null               $orbit   the index of the object it turns around, in SceneRequest::$objects
     * @param int|null               $on      the index of the object that carries it: its at, rotate, from and to are
     *                                        read in that object's frame, and it follows its motion and spin
     * @param list<float>|null       $ring    inner and outer radius of a flat ring around it
     * @param list<string>|null      $from    a segment's start, three formulas
     * @param list<string>|null      $to      a segment's end, three formulas
     * @param list<list<float>>|null $through a tube's points
     * @param list<float>|null       $during  when it exists, in seconds: start, end, then how often it comes back (once
     *                                        without it)
     */
    public function __construct(
        public SceneShape $shape,
        public ?string $name = null,
        public ?array $at = null,
        public array $size = [],
        public ?int $sides = null,
        public ?string $color = null,
        public ?string $opacity = null,
        public ?array $rotate = null,
        public ?float $tilt = null,
        public ?int $orbit = null,
        public ?float $radius = null,
        public string $plane = 'xz',
        public ?float $period = null,
        public ?float $spin = null,
        public ?array $ring = null,
        public bool $glow = false,
        public ?array $from = null,
        public ?array $to = null,
        public ?array $through = null,
        public ?int $on = null,
        public ?array $during = null,
    ) {
    }

    /** The same object, turning around the object of that index in the scene. */
    public function withOrbit(int $index): self
    {
        return clone($this, ['orbit' => $index]);
    }

    /** The same object, carried by the object of that index in the scene. */
    public function withCarrier(int $index): self
    {
        return clone($this, ['on' => $index]);
    }

    /**
     * Only what was written: the browser has the defaults.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_filter(
            ['shape' => $this->shape->value] + get_object_vars($this),
            static fn (mixed $value, string $key): bool => !\in_array($value, [null, [], false], true) && ('plane' !== $key || 'xz' !== $value),
            \ARRAY_FILTER_USE_BOTH,
        );
    }
}
