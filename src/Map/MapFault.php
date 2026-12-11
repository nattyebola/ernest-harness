<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Why a ```map block is unreadable (MapRequest::problems()): what the UndrawableMaps guard tells the model, so that it
 * fixes the block instead of guessing.
 */
enum MapFault: string
{
    /** The block is longer than MapRequest::MAX_BYTES. */
    case TooLong = 'too_long';
    /** A line is not `key: value`. */
    case NoKey = 'no_key';
    /** A key other than title, frame and the annotations. */
    case UnknownKey = 'unknown_key';
    /** Nothing after the key. */
    case Empty = 'empty';
    /** A place neither a name nor a name with (latitude, longitude). */
    case UnreadablePlace = 'unreadable_place';
    /** Fewer places than the annotation needs (AnnotationKind::minPlaces()): an area named instead of drawn, mostly. */
    case TooFewPlaces = 'too_few_places';
    /** More than MapRequest::MAX_PLACES_PER_LINE places in one annotation. */
    case TooManyPlaces = 'too_many_places';
    /** Neither a frame nor an annotation. */
    case Nothing = 'nothing';
    case TooManyPoints = 'too_many_points';
    case TooManyShapes = 'too_many_shapes';
    case TooManyHighlighted = 'too_many_highlighted';
}
