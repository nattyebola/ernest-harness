<?php

declare(strict_types=1);

namespace App\Map;

/**
 * Plane geometry shared by the atlas build and the drawing of a map. Points are flat lists [x0, y0, x1, y1, …] (in
 * degrees in the atlas, in pixels on the map): faster than a list of pairs in PHP, and what the binary format holds.
 */
final class Geo
{
    /**
     * Douglas–Peucker: the points that keep the line within $tolerance of the original. A closed ring keeps its first
     * and last point.
     *
     * @param list<float|int> $points
     *
     * @return list<float|int>
     */
    public static function simplify(array $points, float $tolerance): array
    {
        $count = intdiv(\count($points), 2);
        if ($count <= 2) {
            return $points;
        }

        $keep = array_fill(0, $count, false);
        $keep[0] = $keep[$count - 1] = true;
        $squared = $tolerance * $tolerance;
        // Iterative, so that a ring of 100 000 points does not exhaust the stack.
        $stack = [[0, $count - 1]];
        while ([] !== $stack) {
            [$first, $last] = array_pop($stack);
            $ax = $points[2 * $first];
            $ay = $points[2 * $first + 1];
            $dx = $points[2 * $last] - $ax;
            $dy = $points[2 * $last + 1] - $ay;
            $length = $dx * $dx + $dy * $dy;
            $farthest = -1;
            $max = $squared;
            for ($i = $first + 1; $i < $last; ++$i) {
                $px = $points[2 * $i] - $ax;
                $py = $points[2 * $i + 1] - $ay;
                if (0 == $length) {
                    $distance = $px * $px + $py * $py;
                } else {
                    // Distance to the segment, not the line: a ring's chord has its two ends at the same point.
                    $t = clamp(($px * $dx + $py * $dy) / $length, 0, 1);
                    $ex = $px - $t * $dx;
                    $ey = $py - $t * $dy;
                    $distance = $ex * $ex + $ey * $ey;
                }
                if ($distance > $max) {
                    $max = $distance;
                    $farthest = $i;
                }
            }
            if ($farthest >= 0) {
                $keep[$farthest] = true;
                $stack[] = [$first, $farthest];
                $stack[] = [$farthest, $last];
            }
        }

        $kept = [];
        foreach ($keep as $i => $isKept) {
            if ($isKept) {
                $kept[] = $points[2 * $i];
                $kept[] = $points[2 * $i + 1];
            }
        }

        return $kept;
    }

    /**
     * Sutherland–Hodgman: a ring cut to a rectangle. The result may run along the rectangle's edges; empty when the
     * ring lies outside.
     *
     * @param list<float> $ring
     *
     * @return list<float>
     */
    public static function clipRing(array $ring, float $minX, float $minY, float $maxX, float $maxY): array
    {
        // Each edge: [axis (0 = x, 1 = y), limit, keep the side above the limit].
        foreach ([[0, $minX, true], [0, $maxX, false], [1, $minY, true], [1, $maxY, false]] as [$axis, $limit, $above]) {
            $count = intdiv(\count($ring), 2);
            if (0 === $count) {
                return [];
            }
            $out = [];
            $px = $ring[2 * ($count - 1)];
            $py = $ring[2 * ($count - 1) + 1];
            $pIn = $above ? (0 === $axis ? $px : $py) >= $limit : (0 === $axis ? $px : $py) <= $limit;
            for ($i = 0; $i < $count; ++$i) {
                $cx = $ring[2 * $i];
                $cy = $ring[2 * $i + 1];
                $value = 0 === $axis ? $cx : $cy;
                $cIn = $above ? $value >= $limit : $value <= $limit;
                if ($cIn !== $pIn) {
                    $from = 0 === $axis ? $px : $py;
                    $t = ($limit - $from) / ($value - $from);
                    $out[] = $px + $t * ($cx - $px);
                    $out[] = $py + $t * ($cy - $py);
                }
                if ($cIn) {
                    $out[] = $cx;
                    $out[] = $cy;
                }
                $px = $cx;
                $py = $cy;
                $pIn = $cIn;
            }
            $ring = $out;
        }

        return $ring;
    }

    /**
     * A line cut to a rectangle: the runs of it that cross the rectangle (Liang–Barsky on each segment).
     *
     * @param list<float> $line
     *
     * @return list<list<float>>
     */
    public static function clipLine(array $line, float $minX, float $minY, float $maxX, float $maxY): array
    {
        $runs = [];
        $run = [];
        $count = intdiv(\count($line), 2);
        for ($i = 1; $i < $count; ++$i) {
            $x0 = $line[2 * $i - 2];
            $y0 = $line[2 * $i - 1];
            $x1 = $line[2 * $i];
            $y1 = $line[2 * $i + 1];
            $segment = self::clipSegment($x0, $y0, $x1, $y1, $minX, $minY, $maxX, $maxY);
            if (null === $segment) {
                if (\count($run) >= 4) {
                    $runs[] = $run;
                }
                $run = [];
                continue;
            }
            [$ax, $ay, $bx, $by] = $segment;
            if ([] === $run) {
                $run = [$ax, $ay];
            } elseif ($ax !== $run[\count($run) - 2] || $ay !== $run[\count($run) - 1]) {
                // The segment re-enters the rectangle: a new run.
                if (\count($run) >= 4) {
                    $runs[] = $run;
                }
                $run = [$ax, $ay];
            }
            $run[] = $bx;
            $run[] = $by;
            if ($bx !== $x1 || $by !== $y1) {
                // It leaves the rectangle.
                $runs[] = $run;
                $run = [];
            }
        }
        if (\count($run) >= 4) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * Area of a ring (shoelace), unsigned, in the ring's units squared.
     *
     * @param list<float|int> $ring
     */
    public static function area(array $ring): float
    {
        $count = intdiv(\count($ring), 2);
        $sum = 0.0;
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $sum += $ring[2 * $j] * $ring[2 * $i + 1] - $ring[2 * $i] * $ring[2 * $j + 1];
        }

        return abs($sum) / 2;
    }

    /**
     * @param list<float|int> $ring
     *
     * @return array{float, float, float, float} min x, min y, max x, max y
     */
    public static function bounds(array $ring): array
    {
        $minX = $minY = \INF;
        $maxX = $maxY = -\INF;
        for ($i = 0, $n = \count($ring); $i + 1 < $n; $i += 2) {
            $minX = min($minX, $ring[$i]);
            $maxX = max($maxX, $ring[$i]);
            $minY = min($minY, $ring[$i + 1]);
            $maxY = max($maxY, $ring[$i + 1]);
        }

        return [(float) $minX, (float) $minY, (float) $maxX, (float) $maxY];
    }

    /**
     * @param list<float|int> $ring
     */
    public static function contains(array $ring, float $x, float $y): bool
    {
        $inside = false;
        $count = intdiv(\count($ring), 2);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $xi = $ring[2 * $i];
            $yi = $ring[2 * $i + 1];
            $xj = $ring[2 * $j];
            $yj = $ring[2 * $j + 1];
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = !$inside;
            }
        }

        return $inside;
    }

    /**
     * Where to write a ring's name: its centroid when it falls inside, else the middle of the widest stretch of the
     * horizontal line through it (a crescent, a bay).
     *
     * @param list<float|int> $ring
     *
     * @return array{float, float}
     */
    public static function labelPoint(array $ring): array
    {
        $count = intdiv(\count($ring), 2);
        $area = 0.0;
        $cx = 0.0;
        $cy = 0.0;
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $cross = $ring[2 * $j] * $ring[2 * $i + 1] - $ring[2 * $i] * $ring[2 * $j + 1];
            $area += $cross;
            $cx += ($ring[2 * $j] + $ring[2 * $i]) * $cross;
            $cy += ($ring[2 * $j + 1] + $ring[2 * $i + 1]) * $cross;
        }
        if (0.0 === $area) {
            [$minX, $minY, $maxX, $maxY] = self::bounds($ring);

            return [($minX + $maxX) / 2, ($minY + $maxY) / 2];
        }
        $cx /= 3 * $area;
        $cy /= 3 * $area;
        if (self::contains($ring, $cx, $cy)) {
            return [$cx, $cy];
        }

        $crossings = [];
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $yi = $ring[2 * $i + 1];
            $yj = $ring[2 * $j + 1];
            if (($yi > $cy) !== ($yj > $cy)) {
                $crossings[] = $ring[2 * $i] + ($cy - $yi) / ($yj - $yi) * ($ring[2 * $j] - $ring[2 * $i]);
            }
        }
        sort($crossings);
        $best = null;
        for ($i = 0; $i + 1 < \count($crossings); $i += 2) {
            if (null === $best || $crossings[$i + 1] - $crossings[$i] > $best[1] - $best[0]) {
                $best = [$crossings[$i], $crossings[$i + 1]];
            }
        }

        return null === $best ? [$cx, $cy] : [($best[0] + $best[1]) / 2, $cy];
    }

    /**
     * @return array{float, float, float, float}|null the part of the segment inside the rectangle
     */
    private static function clipSegment(float $x0, float $y0, float $x1, float $y1, float $minX, float $minY, float $maxX, float $maxY): ?array
    {
        $dx = $x1 - $x0;
        $dy = $y1 - $y0;
        $t0 = 0.0;
        $t1 = 1.0;
        foreach ([[-$dx, $x0 - $minX], [$dx, $maxX - $x0], [-$dy, $y0 - $minY], [$dy, $maxY - $y0]] as [$p, $q]) {
            if (0.0 === $p) {
                if ($q < 0) {
                    return null;
                }
                continue;
            }
            $r = $q / $p;
            if ($p < 0) {
                if ($r > $t1) {
                    return null;
                }
                $t0 = max($t0, $r);
            } else {
                if ($r < $t0) {
                    return null;
                }
                $t1 = min($t1, $r);
            }
        }

        return [
            0.0 === $t0 ? $x0 : $x0 + $t0 * $dx,
            0.0 === $t0 ? $y0 : $y0 + $t0 * $dy,
            1.0 === $t1 ? $x1 : $x0 + $t1 * $dx,
            1.0 === $t1 ? $y1 : $y0 + $t1 * $dy,
        ];
    }
}
