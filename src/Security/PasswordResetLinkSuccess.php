<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * A reset link was opened (security.yaml, login_link): the account is logged in and goes straight to its password,
 * which it may choose without the former one for a few minutes (PasswordReset). The link is void from now on
 * (User::$resetLinkVersion): it served once.
 */
final readonly class PasswordResetLinkSuccess implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private PasswordReset $reset,
        private UrlGeneratorInterface $urls,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): RedirectResponse
    {
        $user = $token->getUser();
        if ($user instanceof User) {
            $user->voidResetLinks();
            $this->entityManager->flush();
            $this->reset->allow($user);
        }

        return new RedirectResponse($this->urls->generate('app_profile_password'));
    }
}
