<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\User;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The conversation (and turn) being processed in the worker, for services that cannot reach it otherwise
 * (symfony/ai's events, such as a tool call's, carry no conversation).
 *
 * The turn id is needed apart from the conversation: its turns follow one another, and each one's model calls, costs
 * and metrics are recorded under its own id.
 *
 * A call can also be made for an account outside any conversation (forAccount()): a question spoken into the
 * microphone before its conversation exists, priced at the model chosen for it.
 *
 * This is state in a shared service: acceptable only because the handler sets and clears it
 * itself, and ResetInterface resets it between two messages (kernel.reset) as a safety net.
 */
final class CurrentConversation implements ResetInterface
{
    private ?Conversation $conversation = null;
    private ?string $turnId = null;
    private ?User $account = null;
    private ?string $connector = null;

    public function set(Conversation $conversation, ?string $turnId = null): void
    {
        $this->reset();
        $this->conversation = $conversation;
        $this->turnId = $turnId;
    }

    /**
     * A call for this account without a conversation yet; $connector: the model the conversation will have.
     */
    public function forAccount(User $account, string $connector): void
    {
        $this->reset();
        $this->account = $account;
        $this->connector = $connector;
    }

    /**
     * The account the call is made for: the conversation's owner, else the one given to forAccount().
     */
    public function owner(): ?User
    {
        return $this->conversation?->getOwner() ?? $this->account;
    }

    /**
     * The model (ModelCatalog name) a voice call is priced at: the conversation's, else the one given to forAccount().
     */
    public function connector(): ?string
    {
        return $this->conversation?->getConnector() ?? $this->connector;
    }

    public function get(): ?Conversation
    {
        return $this->conversation;
    }

    public function turnId(): ?string
    {
        return $this->turnId;
    }

    public function reset(): void
    {
        $this->conversation = null;
        $this->turnId = null;
        $this->account = null;
        $this->connector = null;
    }
}
