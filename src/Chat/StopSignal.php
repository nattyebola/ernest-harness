<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the user asked to stop the turn in progress, for code that waits inside a tool: a command running in the
 * sandbox is interrupted at once rather than after its 30 s (RunCommand). Set and cleared by TurnRunner around each
 * turn; reset() is the safety net of a long-running worker.
 */
final class StopSignal implements ResetInterface
{
    /** @var (\Closure(): bool)|null */
    private ?\Closure $requested = null;

    /**
     * @param \Closure(): bool $requested the turn observer's own check (it limits how often the database is read)
     */
    public function watch(\Closure $requested): void
    {
        $this->requested = $requested;
    }

    /**
     * False outside a turn.
     */
    public function requested(): bool
    {
        return $this->requested instanceof \Closure && ($this->requested)();
    }

    public function reset(): void
    {
        $this->requested = null;
    }
}
