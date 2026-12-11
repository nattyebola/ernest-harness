<?php

declare(strict_types=1);

namespace App\Voice;

use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Text read aloud, through symfony/ai's OpenRouter platform (the bridge's SpeechModel and Speech\ModelClient:
 * POST /api/v1/audio/speech). symfony/ai's events apply as for any call: SharingGuard before it, the estimated cost
 * recorded after it (OpenRouterBillingListener, ModelCallRecorder), then corrected (GenerationCostHandler).
 */
final readonly class SpeechSynthesizer
{
    public function __construct(
        #[Autowire(service: 'ai.platform.openrouter')]
        private PlatformInterface $platform,
    ) {
    }

    /**
     * @return string MP3 audio
     *
     * @throws \Symfony\AI\Platform\Exception\ExceptionInterface when OpenRouter refuses or fails
     * @throws \App\Sharing\LimitReached                         when a sharing limit is reached
     * @throws \InvalidArgumentException                         without a model
     */
    public function synthesize(string $text, string $model, string $provider, string $voice): string
    {
        if ('' === $model) {
            throw new \InvalidArgumentException('No speech model.');
        }

        return $this->platform->invoke($model, $text, [
            'voice' => $voice,
            'response_format' => 'mp3',
            // One provider pinned, no fallback, as for the chat connectors.
            'provider' => ['only' => [$provider], 'allow_fallbacks' => false],
        ])->asBinary();
    }
}
