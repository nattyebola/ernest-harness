<?php

declare(strict_types=1);

namespace App\Eval;

use App\Chat\TurnFailure;
use App\Chat\TurnObserver;
use App\Chat\TurnRetry;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * An eval watches a turn through its result (TurnResult, turn_metrics), not while it runs.
 */
final readonly class SilentTurnObserver implements TurnObserver
{
    public function beforeModelCall(): void
    {
    }

    public function beforeToolCall(ToolCall $call): void
    {
    }

    public function text(string $text, bool $complete): void
    {
    }

    public function retrying(TurnRetry $retry): void
    {
    }

    public function stopRequested(): bool
    {
        return false;
    }

    public function stopKind(): string
    {
        return TurnFailure::STOPPED;
    }
}
