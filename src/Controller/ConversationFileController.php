<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Conversation;
use App\Security\ConversationVoter;
use App\Workspace\FileRefused;
use App\Workspace\FileResponses;
use App\Workspace\FileScope;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Hands a file of a conversation's file manager (scratch/ or the account's files) to the browser: download, image
 * preview, zip of a folder. Everything else goes through the FileManager Live Component.
 */
final class ConversationFileController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceFiles $files,
        private readonly FileResponses $responses,
    ) {
    }

    #[Route('/conversations/{id}/files/{path}', name: 'chat_file_download', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    #[IsGranted(ConversationVoter::ACCESS, 'conversation')]
    public function download(Conversation $conversation, string $path): BinaryFileResponse
    {
        return $this->responses->download($this->files->resolveDownload(FileScope::of($conversation), $path) ?? throw $this->createNotFoundException());
    }

    /**
     * Only the types of WorkspaceFiles::PREVIEW_TYPES, read from the content, so the browser never gets anything it
     * could run (no SVG, no HTML renamed .png).
     */
    #[Route('/conversations/{id}/preview/{path}', name: 'chat_file_preview', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    #[IsGranted(ConversationVoter::ACCESS, 'conversation')]
    public function preview(Conversation $conversation, string $path): BinaryFileResponse
    {
        return $this->responses->preview($this->files->resolvePreview(FileScope::of($conversation), $path) ?? throw $this->createNotFoundException());
    }

    /**
     * A folder as a zip ("" for the account's files, "scratch" for the conversation's): the FileManager checked it
     * first and shows why it was refused; here a refusal is a 404.
     */
    #[Route('/conversations/{id}/zip', name: 'chat_file_zip', methods: ['GET'])]
    #[IsGranted(ConversationVoter::ACCESS, 'conversation')]
    public function zip(Conversation $conversation, #[MapQueryParameter] string $path = ''): StreamedResponse
    {
        try {
            $plan = $this->files->zip(FileScope::of($conversation), $path);
        } catch (FileRefused) {
            throw $this->createNotFoundException();
        }

        return $this->responses->zip($plan);
    }
}
