<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\AI\Platform\Result\ToolCall;

/**
 * What a caller of TurnRunner sees of a running turn: the worker signals the page (LiveTurnObserver), the console
 * prints the harness's retries (ConsoleTurnObserver). One object per turn, so it may keep the turn's state.
 */
interface TurnObserver
{
    /**
     * Right before each model call: the agent has just saved the history (the question, then each round of tools).
     */
    public function beforeModelCall(): void;

    /**
     * Right before a tool runs.
     */
    public function beforeToolCall(ToolCall $call): void;

    /**
     * The text of the current model call so far; $complete once the agent call has ended (the guards check it next).
     */
    public function text(string $text, bool $complete): void;

    /**
     * A guard refused the answer: the turn is retried once.
     */
    public function retrying(TurnRetry $retry): void;

    /**
     * True once the user asked to stop the turn: the runner then cancels the agent's execution. Asked on
     * every update of the turn, each streamed token included: an observer that reads a shared store throttles itself.
     */
    public function stopRequested(): bool;

    /**
     * Why the turn stops, once stopRequested() is true: TurnFailure::STOPPED (the user) or TurnFailure::MODEL_OFF (an
     * admin turned the connector off).
     */
    public function stopKind(): string;
}
