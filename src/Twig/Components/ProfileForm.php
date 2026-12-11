<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\User;
use App\EventListener\UserLocaleListener;
use App\Form\ProfileType;
use App\User\UserManager;
use App\Voice\AccountSpeech;
use App\Voice\AccountTranscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Language, time zone, theme and voice of the signed-in account (page "My preferences"). Always the signed-in account: no prop names it.
 *
 * Usage: <twig:ProfileForm />
 */
#[AsLiveComponent]
final class ProfileForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    public function __construct(
        private readonly UserManager $users,
        private readonly AccountSpeech $speech,
        private readonly AccountTranscription $transcription,
    ) {
    }

    /**
     * Saved, then the page reloads: a new language changes the whole page, not only this form; a new theme changes
     * the stylesheets, which Turbo tracks (data-turbo-track="reload"): it loads the page whole.
     */
    #[LiveAction]
    public function save(Request $request): RedirectResponse
    {
        $this->submitForm();

        $user = $this->user();
        $this->users->save($user);
        UserLocaleListener::remember($request, $user->getLocale());
        $this->addFlash('success', 'profile.saved');

        return $this->redirectToRoute('app_profile');
    }

    /**
     * @return FormInterface<User>
     */
    protected function instantiateForm(): FormInterface
    {
        // Live Components protect their actions themselves (POST with a custom Accept header).
        $user = $this->user();
        $speech = $this->speech->allows($user);

        return $this->createForm(ProfileType::class, $user, [
            'csrf_protection' => false,
            'speech' => $speech,
            'voices' => $speech ? $this->speech->voices() : [],
            'default_voice' => $speech ? $this->speech->defaultVoice() : '',
            'transcription' => $this->transcription->allows($user),
        ]);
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
