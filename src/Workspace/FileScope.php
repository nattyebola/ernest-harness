<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\Conversation;
use App\Entity\User;

/**
 * Whose files WorkspaceFiles works on: a conversation (its scratch/ and the account's files, as in the conversation's
 * file manager) or an account alone (the "My files" page, no scratch/).
 */
final readonly class FileScope
{
    private function __construct(
        public User $owner,
        public ?Conversation $conversation,
    ) {
    }

    public static function of(Conversation $conversation): self
    {
        return new self($conversation->getOwner(), $conversation);
    }

    public static function account(User $owner): self
    {
        return new self($owner, null);
    }
}
