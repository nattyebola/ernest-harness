<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Connector;
use App\Entity\SystemPromptOverride;
use App\Entity\SystemPromptSetting;
use App\Form\SystemPromptType;
use App\Repository\ConnectorRepository;
use App\Repository\SystemPromptSettingRepository;
use App\SystemPrompt\SystemPrompts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * An override of the system prompt: the global one (page "System prompt", which also shows
 * the default and the additional instructions) or a connector's (its page, listed in the same section, without the default). The "Override" box shows one
 * text per language; unticked, the texts are kept but none applies.
 *
 * Usage: <twig:SystemPromptForm /> (global) or <twig:SystemPromptForm connector="3" /> (admin pages only; every Live
 * request checks the role again).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class SystemPromptForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    /** The connector's key; '' for the global override. Never writable from the browser. */
    #[LiveProp]
    public string $connector = '';

    public function __construct(
        private readonly SystemPrompts $prompts,
        private readonly SystemPromptSettingRepository $settings,
        private readonly ConnectorRepository $connectors,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    #[LiveAction]
    public function save(): RedirectResponse
    {
        $this->submitForm();

        /** @var array{additions?: array<string, string|null>, overridden: bool, texts: array<string, string|null>} $data */
        $data = $this->getForm()->getData();
        $texts = $this->typed($data['texts']);
        $by = $this->getUser()?->getUserIdentifier() ?? '';
        $now = $this->clock->now();
        $target = $this->target();
        if ($target instanceof Connector) {
            $target->overrideSystemPrompt($data['overridden'], $texts, $now, $by);
        } else {
            $setting = $target ?? new SystemPromptSetting($now, $by);
            $setting->change($data['overridden'], $texts, $now, $by);
            $setting->add($this->typed($data['additions'] ?? []), $now, $by);
            $this->entityManager->persist($setting);
        }
        $this->entityManager->flush();
        $this->addFlash('success', 'admin.system_prompt.saved');

        return '' === $this->connector
            ? $this->redirectToRoute('admin_system_prompt')
            : $this->redirectToRoute('admin_connector_system_prompt', ['id' => $this->connector]);
    }

    public function isGlobal(): bool
    {
        return '' === $this->connector;
    }

    /**
     * Is the box ticked in the form as it stands (not as saved): the texts show as soon as it is ticked.
     */
    public function isOverriding(): bool
    {
        return (bool) ($this->formValues['overridden'] ?? false);
    }

    /**
     * @return array<string, string> locale => the translated default (page "System prompt" only)
     */
    public function getDefaults(): array
    {
        $defaults = [];
        foreach ($this->prompts->locales() as $locale) {
            $defaults[$locale] = $this->prompts->default($locale);
        }

        return $defaults;
    }

    /**
     * @return array<string, string> locale => what a language without text takes: "global" or "default"
     */
    public function getInherited(): array
    {
        $inherited = [];
        foreach ($this->prompts->locales() as $locale) {
            $inherited[$locale] = $this->isGlobal() ? 'default' : $this->prompts->inheritedFrom($locale);
        }

        return $inherited;
    }

    public function getUpdated(): ?SystemPromptSetting
    {
        return $this->isGlobal() ? $this->settings->current() : null;
    }

    /**
     * @return FormInterface<array{additions?: array<string, string|null>, overridden: bool, texts: array<string, string|null>}>
     */
    protected function instantiateForm(): FormInterface
    {
        $target = $this->target();
        $override = $target?->getSystemPrompt() ?? new SystemPromptOverride();
        $blank = array_fill_keys($this->prompts->locales(), '');
        $data = ['overridden' => $override->isOverridden(), 'texts' => array_intersect_key($override->getTexts(), $blank) + $blank];
        if ($this->isGlobal()) {
            $data['additions'] = array_intersect_key($this->settings->current()?->getAdditions() ?? [], $blank) + $blank;
        }

        // Live Components protect their actions themselves (POST with a custom Accept header).
        return $this->createForm(SystemPromptType::class, $data, [
            'additions' => $this->isGlobal(),
            'locales' => $this->prompts->locales(),
            'csrf_protection' => false,
        ]);
    }

    /**
     * @param array<string, string|null> $texts
     *
     * @return array<string, string>
     */
    private function typed(array $texts): array
    {
        return array_map(static fn (?string $text): string => $text ?? '', $texts);
    }

    /**
     * The connector, the global setting (null when none was saved yet).
     */
    private function target(): Connector|SystemPromptSetting|null
    {
        if ($this->isGlobal()) {
            return $this->settings->current();
        }

        // A chat connector only: a voice connector has no system prompt.
        return $this->connectors->findByKey($this->connector) ?? throw new NotFoundHttpException();
    }
}
