<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "Voice": the speech and transcription connectors (the section is the VoiceConnectorList Live Component;
 * its samples: VoiceSampleController).
 */
#[Route('/admin/voice')]
#[IsGranted('ROLE_ADMIN')]
final class VoiceController extends AbstractController
{
    #[Route('', name: 'admin_voice', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/voice/index.html.twig');
    }
}
