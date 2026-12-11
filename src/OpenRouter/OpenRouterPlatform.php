<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\OpenRouter\Transcription\ModelClient as TranscriptionModelClient;
use App\OpenRouter\Transcription\ResultConverter as TranscriptionResultConverter;
use App\OpenRouter\Transcription\TranscriptionModel;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The "openrouter" platform of ai.yaml, plus transcription (one platform for every OpenRouter call). The bridge's
 * Factory builds its provider with a fixed list of model clients, without /api/v1/audio/transcriptions: a
 * TranscriptionModel goes to a provider of our own (Transcription\ModelClient and ResultConverter), every other call to
 * the bridge's platform, unchanged.
 *
 * That provider has the same catalogue, HTTP client (openrouter.client: the learned rate limit) and event dispatcher
 * as the bridge's: SharingGuard checks the call before it, ModelCallRecorder records its exact cost after it.
 */
#[AsDecorator('ai.platform.openrouter')]
final readonly class OpenRouterPlatform implements PlatformInterface
{
    private Provider $transcription;

    public function __construct(
        #[AutowireDecorated]
        private PlatformInterface $inner,
        private OpenRouterModelCatalog $catalog,
        TranscriptionModelClient $client,
        TranscriptionResultConverter $converter,
        EventDispatcherInterface $dispatcher,
    ) {
        $this->transcription = new Provider('openrouter', [$client], [$converter], $catalog, eventDispatcher: $dispatcher);
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        // Resolved only to tell a transcription apart: the bridge's platform still gets the model as it was given.
        $resolved = \is_string($model) ? $this->catalog->getModel($model) : $model;
        if ($resolved instanceof TranscriptionModel) {
            return $this->transcription->invoke($resolved, $input, $options);
        }

        return $this->inner->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->inner->getModelCatalog();
    }
}
