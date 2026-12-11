<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A password chosen again without the former one: allowed only in the session that a
 * reset link just opened (PasswordResetLinkSuccess), for a few minutes, once.
 *
 * Everywhere else the password form asks for the current password: a stolen session is not enough to change it.
 */
final readonly class PasswordReset
{
    // The link itself lasts 5 hours (security.yaml); once opened, the new password is chosen right away.
    public const int WINDOW_SECONDS = 900;
    private const string SESSION_KEY = 'password_reset_until';

    public function __construct(
        private RequestStack $requests,
        private ClockInterface $clock,
    ) {
    }

    public function allow(): void
    {
        $this->requests->getSession()->set(self::SESSION_KEY, $this->clock->now()->getTimestamp() + self::WINDOW_SECONDS);
    }

    public function allowed(): bool
    {
        $session = $this->requests->getCurrentRequest()?->hasSession() ? $this->requests->getSession() : null;
        $until = $session?->get(self::SESSION_KEY);

        return \is_int($until) && $until >= $this->clock->now()->getTimestamp();
    }

    public function done(): void
    {
        $this->requests->getSession()->remove(self::SESSION_KEY);
    }
}
