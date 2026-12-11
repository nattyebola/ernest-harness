<?php

declare(strict_types=1);

namespace App\Tests\Map;

use App\Map\Geo;
use PHPUnit\Framework\TestCase;

final class GeoTest extends TestCase
{
    public function testSimplifyDropsPointsCloserThanTheTolerance(): void
    {
        self::assertSame([0, 0, 10, 0], Geo::simplify([0, 0, 5, 0.1, 10, 0], 0.5));
        self::assertSame([0, 0, 5, 3, 10, 0], Geo::simplify([0, 0, 5, 3, 10, 0], 0.5));
    }

    public function testARingIsCutToTheRectangle(): void
    {
        // A square sticking out to the right of a 10 × 10 box.
        $clipped = Geo::clipRing([5.0, 2.0, 15.0, 2.0, 15.0, 8.0, 5.0, 8.0], 0, 0, 10, 10);

        self::assertEqualsWithDelta(30.0, Geo::area($clipped), 0.001);
        self::assertSame(10.0, Geo::bounds($clipped)[2]);
        self::assertSame([], Geo::clipRing([20.0, 20.0, 30.0, 20.0, 30.0, 30.0], 0, 0, 10, 10), 'Outside.');
    }

    public function testALineIsCutIntoTheRunsInsideTheRectangle(): void
    {
        // In, out, in again.
        $runs = Geo::clipLine([1.0, 5.0, 5.0, 5.0, 15.0, 5.0, 15.0, 6.0, 5.0, 6.0], 0, 0, 10, 10);

        self::assertSame([[1.0, 5.0, 5.0, 5.0, 10.0, 5.0], [10.0, 6.0, 5.0, 6.0]], $runs);
    }

    public function testTheLabelOfACrescentIsInsideIt(): void
    {
        // A "C": its centroid falls in the hollow.
        $ring = [0.0, 0.0, 10.0, 0.0, 10.0, 2.0, 2.0, 2.0, 2.0, 8.0, 10.0, 8.0, 10.0, 10.0, 0.0, 10.0];
        [$x, $y] = Geo::labelPoint($ring);

        self::assertTrue(Geo::contains($ring, $x, $y));
    }
}
