<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\AI\Platform\Bridge\OpenRouter\Speech\ResultConverter;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * The bridge's speech converter (audio bytes), plus the billing ModelCallRecorder reads (OpenRouterResultConverter's
 * METADATA): OpenRouter answers a speech call with the audio and its generation id (X-Generation-Id) only, the exact
 * cost being readable at /api/v1/generation about two minutes later. So the cost here is an estimate, corrected
 * later by GenerationCostHandler.
 *
 * Put in place by OpenRouterBillingListener (ResultEvent), which computes the estimate from the text and the price.
 */
final readonly class OpenRouterSpeechResultConverter implements ResultConverterInterface
{
    private ResultConverter $converter;

    public function __construct(
        private float $estimatedCost,
        private ?string $provider,
    ) {
        $this->converter = new ResultConverter();
    }

    public function supports(Model $model): bool
    {
        return $this->converter->supports($model);
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        $converted = $this->converter->convert($result, $options);

        $generation = $result instanceof RawHttpResult ? $result->getObject()->getHeaders(false)['x-generation-id'][0] ?? null : null;
        $converted->getMetadata()->add(OpenRouterResultConverter::METADATA, [
            'cost' => $this->estimatedCost,
            'provider' => $this->provider,
            'generation' => $generation,
            'estimated' => true,
            'speech' => true,
        ]);

        return $converted;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }
}
