<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\User;
use App\Form\ChangePasswordType;
use App\Security\PasswordReset;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Password change of the signed-in account (profile page), current password required.
 *
 * Usage: <twig:PasswordForm />
 * The passwords never come back in the component's props: PasswordType empties its view value
 * (always_empty), and submitForm() re-reads the props from the view, valid or not.
 */
#[AsLiveComponent]
final class PasswordForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    public function __construct(
        private readonly UserManager $users,
        private readonly PasswordReset $reset,
    ) {
    }

    /**
     * Right after a reset link: the new password without the former one (the template says so).
     */
    public function isResetting(): bool
    {
        return $this->reset->allowed($this->user());
    }

    #[LiveAction]
    public function change(): RedirectResponse
    {
        $this->submitForm();

        /** @var array{newPassword: string} $data */
        $data = $this->getForm()->getData();
        $user = $this->user();
        $this->users->changePassword($user, $data['newPassword']);
        $this->users->save($user);
        $this->reset->done();
        $this->addFlash('success', 'password.changed');

        return $this->redirectToRoute('app_profile_password');
    }

    /**
     * @return FormInterface<array{currentPassword?: string, newPassword: string}|null>
     */
    protected function instantiateForm(): FormInterface
    {
        // Live Components protect their actions themselves (POST with a custom Accept header).
        return $this->createForm(ChangePasswordType::class, null, ['csrf_protection' => false, 'ask_current' => !$this->reset->allowed($this->user())]);
    }

    /**
     * Sent with the action only: no request (and no password on the wire) at each keystroke.
     */
    private function getDataModelValue(): string
    {
        return 'norender|*';
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $user;
    }
}
