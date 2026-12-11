<?php

declare(strict_types=1);

namespace App\SystemPrompt;

use Symfony\Contracts\Service\ResetInterface;

/**
 * The system prompt the turn's first model call carried, as sent (SentSystemPromptInputProcessor): what TurnMetrics
 * keeps, even when an admin changes the override during the turn.
 *
 * Turn state in a shared service: TurnRunner clears it at the start and at the end of every turn, ResetInterface
 * (kernel.reset, between two messages of the worker) as a safety net.
 */
final class SentSystemPrompt implements ResetInterface
{
    private ?string $text = null;

    /** Keeps the first prompt of the turn: a later round of the same turn sends the same history. */
    public function sent(string $text): void
    {
        $this->text ??= $text;
    }

    /** Null when the turn made no model call. */
    public function text(): ?string
    {
        return $this->text;
    }

    public function reset(): void
    {
        $this->text = null;
    }
}
