<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\EventListener\UserLocaleListener;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

final class LocaleController extends AbstractController
{
    use RedirectsBack;

    /**
     * Language switcher of the login page (a visitor; a signed-in account chooses it in its preferences):
     * remembered in the session, and on the account when there is one.
     */
    #[Route('/locale/{locale}', name: 'app_locale', requirements: ['locale' => 'en|fr'], methods: ['POST'])]
    #[IsCsrfTokenValid('switch-locale')]
    public function switch(string $locale, Request $request, UserManager $users, #[CurrentUser] ?User $user): RedirectResponse
    {
        UserLocaleListener::remember($request, $locale);

        if ($user instanceof User) {
            $user->setLocale($locale);
            $users->save($user);
        }

        return $this->back($request);
    }
}
