<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A password chosen again without the former one: allowed only in the session that a
 * reset link just opened (PasswordResetLinkSuccess), for a few minutes, once, and by the account of that link only:
 * the session survives a login as someone else.
 *
 * Everywhere else the password form asks for the current password: a stolen session is not enough to change it.
 */
final readonly class PasswordReset
{
    // The link itself lasts 5 hours (security.yaml); once opened, the new password is chosen right away.
    public const int WINDOW_SECONDS = 900;
    private const string SESSION_KEY = 'password_reset';

    public function __construct(
        private RequestStack $requests,
        private ClockInterface $clock,
    ) {
    }

    public function allow(User $user): void
    {
        $this->requests->getSession()->set(self::SESSION_KEY, [
            'user' => $user->getId(),
            'until' => $this->clock->now()->getTimestamp() + self::WINDOW_SECONDS,
        ]);
    }

    public function allowed(User $user): bool
    {
        $session = $this->requests->getCurrentRequest()?->hasSession() ? $this->requests->getSession() : null;
        $window = $session?->get(self::SESSION_KEY);

        return \is_array($window)
            && $window['user'] === $user->getId()
            && $window['until'] >= $this->clock->now()->getTimestamp();
    }

    public function done(): void
    {
        $this->requests->getSession()->remove(self::SESSION_KEY);
    }
}
