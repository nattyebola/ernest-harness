<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * OpenRouter models, prices and providers (the page is the OpenRouterCatalog Live Component).
 */
#[Route('/admin/openrouter')]
#[IsGranted('ROLE_ADMIN')]
final class OpenRouterController extends AbstractController
{
    #[Route('', name: 'admin_openrouter', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/openrouter/index.html.twig');
    }
}
