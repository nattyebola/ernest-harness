<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * How sure a success rate is: one run proves nothing, and 5/10 against 6/10 is no difference.
 */
final class Wilson
{
    /**
     * The 95 % Wilson interval of $ok successes out of $runs, in percent: with 10 runs, 4/10 and 8/10 still overlap.
     *
     * @return array{float, float}
     */
    public static function interval(int $ok, int $runs, float $z = 1.96): array
    {
        if (0 === $runs) {
            return [0.0, 100.0];
        }
        $p = $ok / $runs;
        $centre = ($p + $z * $z / (2 * $runs)) / (1 + $z * $z / $runs);
        $half = $z * sqrt($p * (1 - $p) / $runs + $z * $z / (4 * $runs * $runs)) / (1 + $z * $z / $runs);

        return [100 * max(0.0, $centre - $half), 100 * min(1.0, $centre + $half)];
    }
}
