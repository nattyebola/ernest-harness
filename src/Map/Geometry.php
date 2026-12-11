<?php

declare(strict_types=1);

namespace App\Map;

enum Geometry
{
    case Polygon;
    case Line;
    case Point;
}
