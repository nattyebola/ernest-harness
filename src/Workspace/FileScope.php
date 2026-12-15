<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\Conversation;
use App\Entity\User;

/**
 * Whose files WorkspaceFiles works on: a conversation (its scratch/ and the account's files, as in the conversation's
 * file manager), an account alone (the "My files" page, no scratch/), or a shelf of the library (the admin section
 * "Library": no account). It says where, never who may: the caller checks the access first.
 */
final readonly class FileScope
{
    private function __construct(
        public ?User $owner,
        public ?Conversation $conversation = null,
        public ?LibraryShelf $shelf = null,
    ) {
    }

    public static function of(Conversation $conversation): self
    {
        return new self($conversation->getOwner(), $conversation);
    }

    public static function account(User $owner): self
    {
        return new self($owner);
    }

    public static function library(LibraryShelf $shelf): self
    {
        return new self(null, shelf: $shelf);
    }

    /**
     * The documents shipped with Ernest change with its code only.
     */
    public function readOnly(): bool
    {
        return LibraryShelf::Ernest === $this->shelf;
    }
}
