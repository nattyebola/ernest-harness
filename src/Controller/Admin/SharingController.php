<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin section "Token quotas": the instance's limits on paid models and each account's share (the section is the
 * SharingForm Live Component).
 */
#[Route('/admin/quotas')]
#[IsGranted('ROLE_ADMIN')]
final class SharingController extends AbstractController
{
    #[Route('', name: 'admin_quotas', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/quotas/index.html.twig');
    }
}
