<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Conversation;
use App\Security\ConversationAccess;
use App\Workspace\WorkspaceFiles;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Files" at the end of the conversation's floating header:
 * how many files the conversation's scratch/ holds, and a click opens the file manager (FileManager, in a modal of the
 * page).
 *
 * Usage: <twig:FilesButton id="files-button" :conversationId="conversation.id.toRfc4122" />
 * (an explicit id: the worker's signal targets this one). Re-rendered when the worker signals a change (live_render)
 * and after an upload from the composer (files:changed).
 */
#[AsLiveComponent]
final class FilesButton
{
    use DefaultActionTrait;

    /** Emitted by another component of the page that stored files (ConversationView: message attachments). */
    public const string CHANGED = 'files:changed';

    /** Signed by Live Components: the browser cannot point the button at another conversation. */
    #[LiveProp]
    public string $conversationId = '';

    private ?Conversation $conversation = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly WorkspaceFiles $files,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    /**
     * Listening re-renders the button, which counts the files again.
     */
    #[LiveListener(self::CHANGED)]
    public function refresh(): void
    {
        // Nothing to do: being called is what re-renders the button.
    }

    public function getCount(): int
    {
        return $this->files->countOf($this->conversation());
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
