<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Chat\TurnFailure;

/**
 * A paid model call refused before it was made (SharingGuard): the turn stops, closed by a note in the thread.
 */
final class LimitReached extends \RuntimeException
{
    /**
     * @param string $kind TurnFailure::SHARE_SPENT, TURN_BUDGET or HARNESS_BUDGET
     */
    public function __construct(public readonly string $kind)
    {
        parent::__construct('Sharing limit reached: '.$kind.'.');
    }

    public static function share(): self
    {
        return new self(TurnFailure::SHARE_SPENT);
    }

    public static function turn(): self
    {
        return new self(TurnFailure::TURN_BUDGET);
    }

    public static function harness(): self
    {
        return new self(TurnFailure::HARNESS_BUDGET);
    }

    /**
     * The limit behind an error, even wrapped by symfony/ai; null for any other error.
     */
    public static function in(\Throwable $error): ?self
    {
        for ($e = $error; $e instanceof \Throwable; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return $e;
            }
        }

        return null;
    }
}
