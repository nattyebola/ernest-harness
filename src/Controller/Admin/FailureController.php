<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Messenger\FailedMessages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "Failures": the messages the worker could not handle, read and deleted, never retried (FailedMessages).
 * A read-only list in plain Twig, deletion through DeleteButton.
 */
#[Route('/admin/failures')]
#[IsGranted('ROLE_ADMIN')]
final class FailureController extends AbstractController
{
    #[Route('', name: 'admin_failures', methods: ['GET'])]
    public function index(FailedMessages $failures): Response
    {
        return $this->render('admin/failure/index.html.twig', ['messages' => $failures->latest(), 'count' => $failures->count(), 'limit' => FailedMessages::LIMIT]);
    }

    #[Route('/{id<\d+>}/delete', name: 'admin_failure_delete', methods: ['POST'])]
    #[IsCsrfTokenValid('delete-failure')]
    public function delete(string $id, FailedMessages $failures): RedirectResponse
    {
        // Already gone (another tab, the console): the list says the rest, no error.
        if ($failures->remove($id)) {
            $this->addFlash('success', 'admin.failure.deleted');
        }

        return $this->redirectToRoute('admin_failures');
    }

    #[Route('/delete', name: 'admin_failure_delete_all', methods: ['POST'])]
    #[IsCsrfTokenValid('delete-failures')]
    public function deleteAll(FailedMessages $failures): RedirectResponse
    {
        $failures->removeAll();
        $this->addFlash('success', 'admin.failure.deleted_all');

        return $this->redirectToRoute('admin_failures');
    }
}
