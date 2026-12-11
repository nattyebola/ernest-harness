<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileController extends AbstractController
{
    /**
     * "My preferences" in two sections, one URL each (templates/profile/layout.html.twig). Their forms are Live
     * Components (ProfileForm, PasswordForm): they validate and save themselves.
     */
    #[Route('/profile', name: 'app_profile', methods: ['GET'])]
    public function edit(): Response
    {
        return $this->render('profile/edit.html.twig');
    }

    #[Route('/profile/password', name: 'app_profile_password', methods: ['GET'])]
    public function password(): Response
    {
        return $this->render('profile/password.html.twig');
    }
}
