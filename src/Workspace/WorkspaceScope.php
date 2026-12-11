<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\User;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * For whom and in which conversation the agent is working right now: decides the Workspace directories.
 *
 * It is not Security's logged-in user: in the worker and the console there is no token,
 * the caller (AgentTurnHandler, agent:chat) sets the scope then clears it.
 * Same pattern as CurrentConversation: shared state, reset between two messages (kernel.reset).
 */
final class WorkspaceScope implements ResetInterface
{
    private ?User $user = null;
    private ?Uuid $conversationId = null;

    public function enter(?User $user, ?Uuid $conversationId): void
    {
        $this->user = $user;
        $this->conversationId = $conversationId;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function conversationId(): ?Uuid
    {
        return $this->conversationId;
    }

    public function reset(): void
    {
        $this->user = null;
        $this->conversationId = null;
    }
}
