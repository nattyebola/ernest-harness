<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\User;
use App\Form\UserAdminType;
use App\Model\ModelAvailability;
use App\User\LastAdministratorException;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\ByteString;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Admin form of an account: email, role, language, time zone, models granted, password.
 *
 * Usage: <twig:UserForm :initialFormData="user" /> (null: a new account).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class UserForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    /** The account edited, null for a new one. Signed by Live Components: the browser cannot swap it. */
    #[LiveProp]
    public ?User $initialFormData = null;

    /**
     * Whether the form was opened on an existing account. Live hydrates an account deleted meanwhile (another tab) as
     * null, which would turn the form into a creation and "Save" would bring the account back: 404 instead.
     */
    #[LiveProp]
    public bool $editing = false;

    public function __construct(
        private readonly UserManager $users,
        private readonly ModelAvailability $availability,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[PostHydrate]
    public function checkTheAccountStillExists(): void
    {
        if ($this->editing && !$this->initialFormData instanceof User) {
            throw $this->createNotFoundException('The account was deleted meanwhile.');
        }
    }

    #[PostMount]
    public function rememberEditing(): void
    {
        $this->editing = $this->initialFormData instanceof User;
    }

    #[LiveAction]
    public function save(): RedirectResponse
    {
        $this->submitForm();

        $form = $this->getForm();
        /** @var User $user */
        $user = $form->getData();
        $plainPassword = $form->get('plainPassword')->getData();
        $creating = null === $user->getId();
        if (\is_string($plainPassword) && '' !== $plainPassword) {
            $this->users->changePassword($user, $plainPassword);
        } elseif ($creating) {
            // Nobody knows it: the account chooses its own through a reset link (PasswordResetLink, on its page).
            $this->users->changePassword($user, ByteString::fromRandom(64)->toString());
        }
        /** @var list<string> $models */
        $models = $form->get('models')->getData();
        $this->availability->setAllowedFor($user, $models);
        try {
            $this->users->save($user);
        } catch (LastAdministratorException $e) {
            // The other administrator lost the role after the form's own check: the same message, on the same field,
            // and the same 422 as a refused form (Live re-renders the component; data-focus-invalid needs that status).
            $form->get('admin')->addError(new FormError($this->translator->trans($e->getMessage(), domain: 'validators')));

            throw new UnprocessableEntityHttpException('The last administrator keeps the role.', $e);
        }
        $this->addFlash('success', 'admin.user.saved');

        // A new account lands on its page, where its reset link is created (its password, when left blank).
        return $creating
            ? $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()])
            : $this->redirectToRoute('admin_user_index');
    }

    /**
     * @return FormInterface<User>
     */
    protected function instantiateForm(): FormInterface
    {
        return $this->createForm(UserAdminType::class, $this->initialFormData ?? new User(), [
            'new_account' => !$this->initialFormData instanceof User,
            // Live Components protect their actions themselves (POST with a custom Accept header).
            'csrf_protection' => false,
        ]);
    }

    /**
     * Sent with the action only: no request (and no password on the wire) at each keystroke.
     */
    private function getDataModelValue(): string
    {
        return 'norender|*';
    }
}
