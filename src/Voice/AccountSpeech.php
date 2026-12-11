<?php

declare(strict_types=1);

namespace App\Voice;

use App\Entity\Connector;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\VoiceConnectors;
use App\OpenRouter\OpenRouterVoiceModels;
use App\Sharing\Sharing;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * An account and the speech connector: who may hear answers read aloud (the voice
 * follows the right to paid models, and the admin's switch), and with which voice (the account's, among the
 * connector's; else the connector's default voice, without a word, when the admin chose another model since).
 */
final readonly class AccountSpeech
{
    public function __construct(
        private VoiceConnectors $connectors,
        private Sharing $sharing,
        private OpenRouterVoiceModels $models,
    ) {
    }

    /**
     * True when the account gets a 🔊 on its answers: the speech connector is on and has a model, and the account may
     * use a paid model.
     */
    public function allows(User $user): bool
    {
        $connector = $this->connector();

        return $connector->isEnabled() && null !== $connector->getModel() && null !== $connector->getVoice() && $this->sharing->takesPart($user);
    }

    /**
     * The voices an account may choose: those the connector's provider publishes for its model, sorted; empty when it
     * publishes none (its own ids are accepted then, by the admin only) or OpenRouter does not answer.
     *
     * @return list<string>
     */
    public function voices(): array
    {
        $connector = $this->connector();
        $model = $connector->getModel();
        $provider = $connector->getProviders()[0] ?? null;
        if (null === $model || null === $provider) {
            return [];
        }
        try {
            $voices = $this->models->find(ConnectorType::Speech, $model)?->voicesOf($provider) ?? [];
        } catch (ExceptionInterface) {
            return [];
        }
        sort($voices);

        return $voices;
    }

    /**
     * The voice the account's answers are read with.
     */
    public function voiceOf(User $user): string
    {
        $chosen = $user->getVoice();

        return null !== $chosen && \in_array($chosen, $this->voices(), true) ? $chosen : $this->defaultVoice();
    }

    /**
     * What the account's answers sound like (model, provider, voice, language, how the text is cut: SpokenText::VERSION),
     * as a short key added to the 🔊 URLs: the browser keeps a chunk a day (ConversationSpeechController), so another
     * voice, language or cut must be another URL.
     */
    public function version(User $user): string
    {
        $connector = $this->connector();

        return substr(hash('xxh3', implode("\0", [(string) $connector->getModel(), $connector->getProviders()[0] ?? '', $this->voiceOf($user), $user->getLocale(), (string) SpokenText::VERSION])), 0, 8);
    }

    public function defaultVoice(): string
    {
        return $this->connector()->getVoice() ?? '';
    }

    public function connector(): Connector
    {
        return $this->connectors->get(ConnectorType::Speech);
    }
}
