<?php

declare(strict_types=1);

namespace App\Command;

use App\Chat\TurnFailure;
use App\Chat\TurnObserver;
use App\Chat\TurnRetry;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * agent:chat's view of a turn: the answer is printed once the turn is over, tool calls
 * by ToolCallTracer (channel "agent"); only the harness's retries are announced here.
 */
final readonly class ConsoleTurnObserver implements TurnObserver
{
    public function __construct(
        private SymfonyStyle $io,
    ) {
    }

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
        $details = [] === $retry->details ? '' : ' ('.implode(' ; ', $retry->details).')';
        // "empty_answer" → "empty answer": the guard's name is enough for a developer's console.
        $this->io->text(\sprintf('<comment>Harness check: %s%s, turn retried.</comment>', str_replace('_', ' ', $retry->guard), $details));
    }

    public function stopRequested(): bool
    {
        // Ctrl+C ends the command itself: no stop request from the console.
        return false;
    }

    public function stopKind(): string
    {
        return TurnFailure::STOPPED;
    }
}
