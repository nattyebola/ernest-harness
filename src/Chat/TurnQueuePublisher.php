<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;

/**
 * Signals the queue's moves to the waiting turns: each Turn component re-renders its place (TurnQueue).
 *
 * Called when the queue moves: a turn taken by a worker (AgentTurnHandler, once its row says so), stopped while queued
 * or found orphaned (TurnCloser), deleted with its conversation (ConversationDeleter).
 */
final readonly class TurnQueuePublisher
{
    public function __construct(
        private TurnQueue $queue,
        private LivePublisher $live,
    ) {
    }

    /**
     * The picked-up turn switches from "waiting" to "thinking…", and every waiting turn moves up.
     */
    public function started(Conversation $conversation, string $turnId): void
    {
        $this->live->refresh($conversation, LivePublisher::turn($turnId));
        $this->waiting();
    }

    /**
     * Every waiting turn gets its current position.
     */
    public function waiting(): void
    {
        foreach ($this->queue->waiting() as $turn) {
            $this->live->refresh($turn->getConversation(), LivePublisher::turn($turn->getId()));
        }
    }
}
