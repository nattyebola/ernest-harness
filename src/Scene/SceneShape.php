<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * The shapes a ```scene block draws: a few general solids the model composes into anything
 * (a mammoth of ellipsoids and tubes, a crank of boxes moving by formulas), never a model of a subject.
 */
enum SceneShape: string
{
    /** `size r`, or `size rx, ry, rz` for a stretched one. */
    case Sphere = 'sphere';
    /** `size side`, or `size width, height, depth`. */
    case Box = 'box';
    /** `size radius, height`; `sides n` for a prism. */
    case Cylinder = 'cylinder';
    /** `size radius, height`; `sides n` for a pyramid. */
    case Cone = 'cone';
    /** A smooth tube `through` points; `size radius`. */
    case Tube = 'tube';
    /** `from` and `to`. */
    case Line = 'line';
    case Arrow = 'arrow';
    /** A dot and its label. */
    case Point = 'point';

    /**
     * How many numbers `size` takes: the first is the default when only some are given.
     *
     * @return list<int>
     */
    public function sizes(): array
    {
        return match ($this) {
            self::Sphere, self::Box => [1, 3],
            self::Cylinder, self::Cone => [1, 2],
            self::Tube => [1],
            self::Line, self::Arrow, self::Point => [],
        };
    }

    public function isSegment(): bool
    {
        return self::Line === $this || self::Arrow === $this;
    }
}
