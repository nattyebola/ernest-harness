<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\SharingSetting;
use App\Entity\User;
use App\Form\SharingType;
use App\Repository\SharingSettingRepository;
use App\Sharing\AccountShare;
use App\Sharing\Forecast;
use App\Sharing\Limits;
use App\Sharing\Sharing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Admin section "Token quotas": the sharing limits (envelope and turn budget in tokens, safety net in dollars), then
 * each account's share and what it used this month.
 *
 * Usage: <twig:SharingForm /> (admin pages only; every Live request checks the role again).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class SharingForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    public function __construct(
        private readonly Sharing $sharing,
        private readonly SharingSettingRepository $settings,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    #[LiveAction]
    public function save(): RedirectResponse
    {
        $this->submitForm();

        /** @var array{monthlyTokens: int, turnTokens: int, monthlyDollars: float} $data */
        $data = $this->getForm()->getData();
        $user = $this->getUser();
        $by = $user instanceof User ? $user->getUserIdentifier() : '';
        $now = $this->clock->now();
        $setting = $this->settings->current();
        if (!$setting instanceof SharingSetting) {
            $this->entityManager->persist(new SharingSetting($data['monthlyTokens'], $data['turnTokens'], $data['monthlyDollars'], $now, $by));
        } else {
            $setting->change($data['monthlyTokens'], $data['turnTokens'], $data['monthlyDollars'], $now, $by);
        }
        $this->entityManager->flush();
        $this->addFlash('success', 'admin.sharing.saved');

        return $this->redirectToRoute('admin_quotas');
    }

    public function getLimits(): Limits
    {
        return $this->sharing->limits();
    }

    /**
     * @return list<AccountShare>
     */
    public function getAccounts(): array
    {
        return $this->sharing->accounts();
    }

    /**
     * The common envelope: left to share, its dollar equivalent, the month's projection.
     */
    public function getForecast(): Forecast
    {
        return $this->sharing->forecast();
    }

    /**
     * What the whole harness spent this month, real price (console calls included).
     */
    public function getHarnessSpend(): float
    {
        return $this->sharing->harnessSpend();
    }

    /**
     * @return FormInterface<array{monthlyTokens: int, turnTokens: int, monthlyDollars: float}>
     */
    protected function instantiateForm(): FormInterface
    {
        $limits = $this->sharing->limits();

        // Live Components protect their actions themselves (POST with a custom Accept header).
        return $this->createForm(SharingType::class, [
            'monthlyTokens' => $limits->monthlyTokens,
            'turnTokens' => $limits->turnTokens,
            'monthlyDollars' => $limits->monthlyDollars,
        ], ['csrf_protection' => false]);
    }
}
