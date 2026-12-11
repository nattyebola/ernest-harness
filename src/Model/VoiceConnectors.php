<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Connector;
use App\OpenRouter\OpenRouterVoiceModels;
use App\OpenRouter\VoiceModel;
use App\Repository\ConnectorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * The two voice connectors: speech (answers read aloud) and transcription (questions
 * spoken into the microphone), shown in the admin section "Voice", never deleted, turned off with their switch. Each exists
 * once: created at first use with its default model (app.voice, Voxtral, chosen in a blind test), then changed
 * by an admin among OpenRouter's speech or transcription models.
 */
final readonly class VoiceConnectors
{
    /** Who created a voice connector, until an admin changes it. */
    public const string CREATED_BY = 'harness';

    /**
     * @param array{speech: array{model: string, provider: string, voice: string}, transcription: array{model: string, provider: string}} $defaults
     */
    public function __construct(
        private ConnectorRepository $connectors,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private OpenRouterVoiceModels $models,
        private LockFactory $locks,
        #[Autowire(param: 'app.voice')]
        private array $defaults,
    ) {
    }

    /**
     * The voice connector of this type, created with its default model the first time.
     */
    public function get(ConnectorType $type): Connector
    {
        $connector = $this->connectors->voice($type);
        if ($connector instanceof Connector) {
            return $connector;
        }

        // Two first uses at the same time (the site and the worker, two tabs) would create two rows: one creation at a
        // time, and whoever waited reads the row the other one created.
        $lock = $this->locks->createLock('voice-connector-'.$type->value, ttl: 30.0);
        $lock->acquire(true);
        try {
            $connector = $this->connectors->voice($type);
            if ($connector instanceof Connector) {
                return $connector;
            }

            $connector = new Connector($type, $this->clock->now(), self::CREATED_BY);
            if (ConnectorType::Speech === $type) {
                $default = $this->defaults['speech'];
                $connector->chooseVoice($default['model'], [$default['provider']], $default['voice'], $this->clock->now(), self::CREATED_BY);
            } else {
                $default = $this->defaults['transcription'];
                $connector->choose($default['model'], [$default['provider']], $this->clock->now(), self::CREATED_BY);
            }
            $this->entityManager->persist($connector);
            $this->entityManager->flush();

            return $connector;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<Connector> speech, then transcription
     */
    public function all(): array
    {
        return [$this->get(ConnectorType::Speech), $this->get(ConnectorType::Transcription)];
    }

    /**
     * Pins a voice connector on one provider of one model and, for speech, the voice accounts get by default.
     *
     * @throws \InvalidArgumentException when the model, the provider or the voice is not one OpenRouter lists for it
     * @throws ExceptionInterface        when OpenRouter does not answer and no list was ever stored
     */
    public function choose(Connector $connector, string $model, string $provider, ?string $voice, string $by): void
    {
        $type = $connector->getType();
        $found = $type->isVoice() ? $this->models->find($type, $model) : null;
        if (!$found instanceof VoiceModel || !isset($found->providers[$provider])) {
            throw new \InvalidArgumentException(\sprintf('"%s" at "%s" is not an OpenRouter %s model.', $model, $provider, $type->value));
        }

        if (ConnectorType::Transcription === $type) {
            $connector->choose($model, [$provider], $this->clock->now(), $by);
        } else {
            $connector->chooseVoice($model, [$provider], $this->speechVoice($model, $provider, $voice), $this->clock->now(), $by);
        }
        $this->entityManager->flush();
    }

    /**
     * Checks that OpenRouter lists this speech model at this provider with this voice.
     *
     * @return string the voice, trimmed
     *
     * @throws \InvalidArgumentException when it does not
     * @throws ExceptionInterface        when OpenRouter does not answer and no list was ever stored
     */
    public function speechVoice(string $model, string $provider, ?string $voice): string
    {
        $found = $this->models->find(ConnectorType::Speech, $model);
        $voices = $found?->voicesOf($provider) ?? [];
        $voice = trim($voice ?? '');
        // A provider that publishes no list accepts its own voice ids: any non-empty one is kept (as long as an
        // account's choice can hold it: User::$voice).
        if (!$found instanceof VoiceModel || !isset($found->providers[$provider]) || '' === $voice || mb_strlen($voice) > Connector::VOICE_LENGTH
            || ([] !== $voices && !\in_array($voice, $voices, true))) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a voice of "%s" at "%s".', $voice, $model, $provider));
        }

        return $voice;
    }

    public function enable(Connector $connector, bool $enabled, string $by): void
    {
        $connector->enable($enabled, $this->clock->now(), $by);
        $this->entityManager->flush();
    }
}
