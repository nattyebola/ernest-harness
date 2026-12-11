<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Back to the page a switcher was used on (today the login page's language link, LocaleController: a signed-in
 * account chooses language and theme in "My preferences"), only if it is on this site (no open redirect).
 */
trait RedirectsBack
{
    private function back(Request $request): RedirectResponse
    {
        $referer = (string) $request->headers->get('referer');

        return str_starts_with($referer, $request->getSchemeAndHttpHost().'/')
            ? new RedirectResponse($referer)
            : $this->redirectToRoute('app_home');
    }
}
