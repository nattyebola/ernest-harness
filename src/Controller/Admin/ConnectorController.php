<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Connector;
use App\Model\Connectors;
use App\Repository\TurnRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "Connectors": the chat connectors' list and its buttons are a Live Component (ConnectorList); deleting
 * one is a plain POST (DeleteButton: Turbo's confirmation). The voice connectors have their own section (VoiceController).
 */
#[Route('/admin/connectors')]
#[IsGranted('ROLE_ADMIN')]
final class ConnectorController extends AbstractController
{
    #[Route('', name: 'admin_connector_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/connector/index.html.twig');
    }

    #[Route('/{id<\d+>}/delete', name: 'admin_connector_delete', methods: ['POST'])]
    #[IsCsrfTokenValid('delete-connector')]
    public function delete(Connector $connector, Connectors $connectors, TurnRepository $turns): RedirectResponse
    {
        // The voice connectors have no delete button: they are turned off instead.
        if (!$connector->isDeletable()) {
            throw $this->createNotFoundException();
        }
        // A turn or an eval series on its model would fail halfway: the admin waits for it to end (or cancels the series).
        if ($turns->hasActiveOn($connector->getKey()) || $connectors->isEvaluated($connector)) {
            $this->addFlash('warning', 'admin.connectors.busy');

            return $this->redirectToRoute('admin_connector_index');
        }
        $connectors->delete($connector);
        $this->addFlash('success', 'admin.connectors.deleted');

        return $this->redirectToRoute('admin_connector_index');
    }
}
