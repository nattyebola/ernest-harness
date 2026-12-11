<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils, #[CurrentUser] ?UserInterface $user): Response
    {
        if ($user instanceof UserInterface) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    /**
     * A reset link created by an admin (security.yaml, login_link): its GET shows a button posting to the same URL (the
     * link's query), which the firewall authenticates: a link previewer never uses it up. An expired or used link is refused there, on the login page.
     */
    #[Route('/login/reset', name: 'app_password_reset', methods: ['GET', 'POST'])]
    public function passwordReset(): Response
    {
        return $this->render('security/password_reset.html.twig');
    }

    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the firewall (security.yaml > logout).');
    }
}
