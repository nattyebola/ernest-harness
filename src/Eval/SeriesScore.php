<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * The global score of a finished eval series, to compare series at a glance: the mean
 * of its scenarios' pass rates (each scenario weighs the same; an EXTRA trial passes, like everywhere), shown as a
 * percentage next to the cost of one trial. Only series of the same files compare.
 */
final readonly class SeriesScore
{
    /**
     * @param list<string> $files the series' eval files: two scores compare only on the same ones
     */
    public function __construct(
        /** From 0 to 1. */
        public float $rate,
        public int $trials,
        /** US dollars (OpenRouter's exact cost); 0 for a local model. */
        public float $costPerTrial,
        public array $files,
        /** How many scenarios it covers: a score on 1 scenario does not compare with one on 9. */
        public int $scenarios,
    ) {
    }

    /**
     * Whether two scores compare: the same eval files, in any order.
     */
    public function comparesWith(self $other): bool
    {
        $mine = $this->files;
        $theirs = $other->files;
        sort($mine);
        sort($theirs);

        return $mine === $theirs;
    }

    public function percent(): int
    {
        return (int) round($this->rate * 100);
    }
}
