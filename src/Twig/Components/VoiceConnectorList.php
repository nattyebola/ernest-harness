<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Connector;
use App\Model\ConnectorType;
use App\Model\VoiceConnectors;
use App\OpenRouter\OpenRouterVoiceModels;
use App\OpenRouter\VoiceModel;
use App\OpenRouter\VoicePrice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Admin section "Voice": the speech and transcription connectors, each
 * with its model, provider and (speech) default voice, its switch, and a form to choose among OpenRouter's speech or
 * transcription models. No delete button: a voice connector is turned off instead.
 *
 * Usage: <twig:VoiceConnectorList />
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class VoiceConnectorList extends AbstractController
{
    use DefaultActionTrait;

    /** Type ("speech", "transcription") whose form is open; '' for none. Set by the actions
     * only: never writable from the browser. */
    #[LiveProp]
    public string $editing = '';

    /** Model chosen in the form; another one resets the provider and the voice. */
    #[LiveProp(writable: true, onUpdated: 'onModelUpdated')]
    public string $model = '';

    #[LiveProp(writable: true, onUpdated: 'onProviderUpdated')]
    public string $provider = '';

    #[LiveProp(writable: true)]
    public string $voice = '';

    /** The form was refused (unknown model, provider or voice), this render only. */
    public bool $refused = false;

    public function __construct(
        private readonly VoiceConnectors $connectors,
        private readonly OpenRouterVoiceModels $models,
    ) {
    }

    /**
     * @return list<Connector> speech, then transcription
     */
    public function getConnectors(): array
    {
        return $this->connectors->all();
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $type, #[LiveArg] bool $enabled): void
    {
        $this->connectors->enable($this->connectors->get($this->voiceType($type)), $enabled, $this->getUser()?->getUserIdentifier() ?? '');
    }

    /**
     * Opens the form of a connector, filled with its current choice.
     */
    #[LiveAction]
    public function edit(#[LiveArg] string $type): void
    {
        $connector = $this->connectors->get($this->voiceType($type));
        $this->editing = $type;
        $this->model = $connector->getModel() ?? '';
        $this->provider = $connector->getProviders()[0] ?? '';
        $this->voice = $connector->getVoice() ?? '';
    }

    #[LiveAction]
    public function cancelEdit(): void
    {
        $this->editing = '';
        $this->model = $this->provider = $this->voice = '';
    }

    #[LiveAction]
    public function save(): void
    {
        $connector = $this->connectors->get($this->voiceType($this->editing));
        try {
            $this->connectors->choose($connector, $this->model, $this->provider, '' === $this->voice ? null : $this->voice, $this->getUser()?->getUserIdentifier() ?? '');
        } catch (\InvalidArgumentException|ExceptionInterface) {
            $this->refused = true;

            return;
        }
        $this->cancelEdit();
    }

    public function onModelUpdated(): void
    {
        $this->provider = array_key_first($this->getChosenModel()->providers ?? []) ?? '';
        $this->onProviderUpdated();
    }

    public function onProviderUpdated(): void
    {
        $voices = $this->getVoices();
        if (!\in_array($this->voice, $voices, true)) {
            $this->voice = $voices[0] ?? '';
        }
    }

    /**
     * OpenRouter's models of the open form's type, by name; null when OpenRouter does not answer.
     *
     * @return array<string, VoiceModel>|null
     */
    public function getModels(): ?array
    {
        if ('' === $this->editing) {
            return [];
        }
        try {
            $models = $this->models->all($this->voiceType($this->editing));
        } catch (ExceptionInterface) {
            return null;
        }
        uasort($models, static fn (VoiceModel $a, VoiceModel $b): int => strcasecmp($a->name, $b->name));

        return $models;
    }

    public function getChosenModel(): ?VoiceModel
    {
        return $this->getModels()[$this->model] ?? null;
    }

    /**
     * @return array<string, VoicePrice> each provider's price for the chosen model, by slug
     */
    public function getProviderPrices(): array
    {
        $model = $this->getChosenModel();

        return $model instanceof VoiceModel ? $this->models->providerPrices($this->voiceType($this->editing), $model->id) : [];
    }

    /**
     * @return list<string> the voices the chosen provider publishes for the chosen model, sorted (OpenRouter mixes them)
     */
    public function getVoices(): array
    {
        $voices = $this->getChosenModel()?->voicesOf($this->provider) ?? [];
        natcasesort($voices);

        return array_values($voices);
    }

    private function voiceType(string $type): ConnectorType
    {
        $voiceType = ConnectorType::tryFrom($type);
        if (!$voiceType?->isVoice()) {
            throw new NotFoundHttpException();
        }

        return $voiceType;
    }
}
