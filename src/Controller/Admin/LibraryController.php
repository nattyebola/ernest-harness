<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Workspace\FileRefused;
use App\Workspace\FileResponses;
use App\Workspace\FileScope;
use App\Workspace\LibraryShelf;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "Library": the reference documents every account's agent reads (App\Workspace\Library), in the
 * FileManager Live Component; and what hands one of them to the browser, as FileController does for "My files".
 */
#[Route('/admin/library')]
#[IsGranted('ROLE_ADMIN')]
final class LibraryController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceFiles $files,
        private readonly FileResponses $responses,
    ) {
    }

    #[Route('', name: 'admin_library', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/library/index.html.twig');
    }

    #[Route('/{shelf}/download/{path}', name: 'admin_library_download', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    public function download(LibraryShelf $shelf, string $path): BinaryFileResponse
    {
        return $this->responses->download($this->files->resolveDownload(FileScope::library($shelf), $path) ?? throw $this->createNotFoundException());
    }

    #[Route('/{shelf}/preview/{path}', name: 'admin_library_preview', requirements: ['path' => Requirement::CATCH_ALL], methods: ['GET'])]
    public function preview(LibraryShelf $shelf, string $path): BinaryFileResponse
    {
        return $this->responses->preview($this->files->resolvePreview(FileScope::library($shelf), $path) ?? throw $this->createNotFoundException());
    }

    /**
     * The FileManager checked the zip first and shows why it was refused; here a refusal is a 404.
     */
    #[Route('/{shelf}/zip', name: 'admin_library_zip', methods: ['GET'])]
    public function zip(LibraryShelf $shelf, #[MapQueryParameter] string $path = ''): StreamedResponse
    {
        try {
            return $this->responses->zip($this->files->zip(FileScope::library($shelf), $path));
        } catch (FileRefused) {
            throw $this->createNotFoundException();
        }
    }
}
