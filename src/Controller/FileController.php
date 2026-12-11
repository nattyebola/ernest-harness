<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Workspace\FileRefused;
use App\Workspace\FileResponses;
use App\Workspace\FileScope;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The "My files" page: the account's files, outside any conversation (no scratch/), in the FileManager Live Component;
 * and what hands one of them to the browser (download, image preview, zip of a folder).
 */
final class FileController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceFiles $files,
        private readonly FileResponses $responses,
    ) {
    }

    #[Route('/files', name: 'app_files', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('files/index.html.twig');
    }

    #[Route('/files/download/{path}', name: 'app_file_download', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    public function download(#[CurrentUser] User $user, string $path): BinaryFileResponse
    {
        return $this->responses->download($this->files->resolveDownload(FileScope::account($user), $path) ?? throw $this->createNotFoundException());
    }

    #[Route('/files/preview/{path}', name: 'app_file_preview', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    public function preview(#[CurrentUser] User $user, string $path): BinaryFileResponse
    {
        return $this->responses->preview($this->files->resolvePreview(FileScope::account($user), $path) ?? throw $this->createNotFoundException());
    }

    /**
     * The FileManager checked the zip first and shows why it was refused; here a refusal is a 404.
     */
    #[Route('/files/zip', name: 'app_file_zip', methods: ['GET'])]
    public function zip(#[CurrentUser] User $user, #[MapQueryParameter] string $path = ''): StreamedResponse
    {
        try {
            return $this->responses->zip($this->files->zip(FileScope::account($user), $path));
        } catch (FileRefused) {
            throw $this->createNotFoundException();
        }
    }
}
