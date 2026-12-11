<?php

declare(strict_types=1);

namespace App\Voice;

use App\Entity\Connector;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\VoiceConnectors;
use App\Sharing\Sharing;

/**
 * An account and the transcription connector: who gets the microphone. The voice
 * follows the right to paid models, and the admin's switch.
 */
final readonly class AccountTranscription
{
    public function __construct(
        private VoiceConnectors $connectors,
        private Sharing $sharing,
    ) {
    }

    /**
     * True when the account gets a microphone in the composer: the transcription connector is on and has a model and
     * a provider, and the account may use a paid model.
     */
    public function allows(User $user): bool
    {
        $connector = $this->connector();

        return $connector->isEnabled() && null !== $connector->getModel() && [] !== $connector->getProviders() && $this->sharing->takesPart($user);
    }

    public function connector(): Connector
    {
        return $this->connectors->get(ConnectorType::Transcription);
    }
}
