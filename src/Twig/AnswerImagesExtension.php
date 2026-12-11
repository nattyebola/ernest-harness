<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Conversation;
use App\Repository\ConversationRepository;
use App\Workspace\FileScope;
use App\Workspace\WorkspaceFiles;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Twig\Attribute\AsTwigFunction;

/**
 * An image of the workspace shown by an ```image block (chat/_image.html.twig, docs/rendering.md): the file as
 * it is when the page renders, through the file manager's preview route (its type read from the content, never SVG).
 */
final readonly class AnswerImagesExtension
{
    public function __construct(
        private ConversationRepository $conversations,
        private WorkspaceFiles $files,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Where the browser loads it and its size (kept while it decodes), or null when the file is gone or is not an image
     * the page shows.
     *
     * @return array{url: string, width: int|null, height: int|null}|null
     */
    #[AsTwigFunction('workspace_image')]
    public function workspaceImage(?string $conversationId, string $path): ?array
    {
        $conversation = null !== $conversationId && Uuid::isValid($conversationId) ? $this->conversations->find(Uuid::fromString($conversationId)) : null;
        $image = $conversation instanceof Conversation ? $this->files->resolvePreview(FileScope::of($conversation), $path) : null;
        if (null === $image) {
            return null;
        }
        // No component reads an image's size; getimagesize() reads only its header.
        $size = getimagesize($image['file']) ?: null;

        return [
            'url' => $this->urls->generate('chat_file_preview', ['id' => $conversationId, 'path' => $path]),
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
        ];
    }
}
