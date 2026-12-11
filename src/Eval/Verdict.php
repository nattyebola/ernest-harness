<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * The verdict of a check, and of a trial (its worst check).
 */
enum Verdict: string
{
    case Ok = 'ok';
    // Passed: the expected value is there, with another one of the same scale next to it (a variant the model gives
    // as well, "without exceptional bonuses"). A tag only: it counts as OK everywhere.
    case Extra = 'extra';
    case Wrong = 'wrong';

    /**
     * The verdicts of a passed trial, as stored ("ok", "extra").
     *
     * @return list<string>
     */
    public static function passedValues(): array
    {
        return [self::Ok->value, self::Extra->value];
    }

    public function passed(): bool
    {
        return self::Wrong !== $this;
    }

    public function worst(self $other): self
    {
        return $this->rank() >= $other->rank() ? $this : $other;
    }

    private function rank(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Extra => 1,
            self::Wrong => 2,
        };
    }
}
