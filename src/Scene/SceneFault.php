<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * Why a ```scene block is unreadable (SceneRequest::problems()): what the UndrawableScenes guard tells the model, so
 * that it fixes the block instead of guessing.
 */
enum SceneFault: string
{
    /** The block is longer than SceneRequest::MAX_BYTES. */
    case TooLong = 'too_long';
    /** A line is not `shape: name | option value | …`. */
    case NoKey = 'no_key';
    /** A shape other than SceneShape's. */
    case UnknownShape = 'unknown_shape';
    /** A label written before the shape, `Piston: box: piston | …` (seen in a real answer, a whole crank so). */
    case NameBeforeShape = 'name_before_shape';
    /** An option other than SceneRequest::OPTIONS. */
    case UnknownOption = 'unknown_option';
    /** An option whose value is not what it takes: a number, three numbers or formulas, a name and a radius. */
    case BadValue = 'bad_value';
    /** A line or arrow without both `from` and `to`, a tube through fewer than two points. */
    case MissingPoints = 'missing_points';
    /** An `orbit` or an `on` naming no other object of the scene, or objects hanging on each other in a loop. */
    case UnknownName = 'unknown_name';
    /** An object both carried (`on`) and orbiting: the carrier is what turns around. */
    case CarriedOrbit = 'carried_orbit';
    /** A `ring` that stays inside its own opaque sphere: nothing of it would show. */
    case HiddenRing = 'hidden_ring';
    /** No object at all. */
    case Nothing = 'nothing';
    /** More than SceneRequest::MAX_OBJECTS objects. */
    case TooManyObjects = 'too_many_objects';
}
