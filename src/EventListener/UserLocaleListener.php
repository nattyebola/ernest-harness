<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * "Sticky" language: the profile's (or the one chosen in the switcher), remembered in the session.
 *
 * It is set in the _locale attribute before Symfony's LocaleListener (priority 16),
 * which then prefers it to the browser's Accept-Language header.
 */
final readonly class UserLocaleListener
{
    public const string SESSION_KEY = '_locale';

    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        #[Autowire(param: 'kernel.enabled_locales')]
        private array $enabledLocales,
    ) {
    }

    #[AsEventListener(priority: 20)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // No existing session = visitor without a preference: don't start a session for nothing.
        if (!$event->isMainRequest() || $request->attributes->has('_locale') || !$request->hasPreviousSession()) {
            return;
        }

        $locale = $request->getSession()->get(self::SESSION_KEY);
        if (\is_string($locale) && \in_array($locale, $this->enabledLocales, true)) {
            $request->attributes->set('_locale', $locale);
        }
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User) {
            self::remember($event->getRequest(), $user->getLocale());
        }
    }

    public static function remember(Request $request, string $locale): void
    {
        $request->getSession()->set(self::SESSION_KEY, $locale);
        $request->setLocale($locale);
    }
}
