<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Forgotten password" on an account's admin page: creates a reset link for the
 * admin to hand over (no mailer). Symfony's login link (security.yaml): 5 hours, once, void as soon as the password
 * changes or another link is created (User::$resetLinkVersion); opened, it lets the account choose a new password
 * without the former one (PasswordReset).
 *
 * The link is never stored: shown once, in this component's state, to the admin who asked for it.
 *
 * Usage: <twig:PasswordResetLink :user="user" />
 */
#[AsLiveComponent]
#[IsGranted('ROLE_ADMIN')]
final class PasswordResetLink extends AbstractController
{
    use DefaultActionTrait;

    /** Signed by Live Components: the browser cannot swap it for another account. */
    #[LiveProp]
    public ?User $user = null;

    #[LiveProp]
    public ?string $link = null;

    #[LiveProp]
    public ?\DateTimeImmutable $expiresAt = null;

    public function __construct(
        private readonly LoginLinkHandlerInterface $links,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[LiveAction]
    public function create(): void
    {
        if (!$this->user instanceof User) {
            // Deleted meanwhile (another tab).
            throw $this->createNotFoundException('The account was deleted meanwhile.');
        }
        // A link handed to the wrong person is void as soon as the admin creates another one.
        $this->user->voidResetLinks();
        $this->entityManager->flush();
        $details = $this->links->createLoginLink($this->user);
        $this->link = $details->getUrl();
        $this->expiresAt = $details->getExpiresAt();
    }
}
