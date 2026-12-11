<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liveness probe for the container healthcheck (compose.yaml, service "php").
 *
 * Answering proves that Caddy, the FrankenPHP worker and the Symfony kernel serve requests.
 * It deliberately touches neither the database nor Ollama: the previous probe (/api) built
 * the whole API Platform documentation every 10 seconds.
 */
final class HealthController extends AbstractController
{
    #[Route('/health', name: 'app_health', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response(null, Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }
}
