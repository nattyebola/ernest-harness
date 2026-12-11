<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\ConnectorRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "System prompt", the only place for prompts: the global override, with the default it replaces, and the
 * list of the chat connectors (SystemPromptForm); a connector's own override on its page.
 */
#[Route('/admin/system-prompt')]
#[IsGranted('ROLE_ADMIN')]
final class SystemPromptController extends AbstractController
{
    #[Route('', name: 'admin_system_prompt', methods: ['GET'])]
    public function index(ConnectorRepository $connectors): Response
    {
        return $this->render('admin/system_prompt/index.html.twig', ['connectors' => $connectors->ordered()]);
    }

    /**
     * A chat connector's own system prompt, above the global one; a voice connector has none (404).
     */
    #[Route('/{id<\d+>}', name: 'admin_connector_system_prompt', methods: ['GET'])]
    public function connector(string $id, ConnectorRepository $connectors): Response
    {
        $connector = $connectors->findByKey($id) ?? throw $this->createNotFoundException();

        return $this->render('admin/system_prompt/connector.html.twig', ['connector' => $connector]);
    }
}
