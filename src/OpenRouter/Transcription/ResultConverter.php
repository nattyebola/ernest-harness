<?php

declare(strict_types=1);

namespace App\OpenRouter\Transcription;

use App\OpenRouter\OpenRouterPayloads;
use App\OpenRouter\OpenRouterResultConverter;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * OpenRouter's transcription: {"text": "…", "usage": {"seconds", "cost", …}}. The text, plus the billing
 * ModelCallRecorder reads (OpenRouterResultConverter's METADATA): unlike speech, the exact cost comes with the answer.
 */
final readonly class ResultConverter implements ResultConverterInterface
{
    use HttpStatusErrorHandlingTrait;

    public function __construct(
        private OpenRouterPayloads $payloads,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof TranscriptionModel;
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        if (!$result instanceof RawHttpResult) {
            throw new RuntimeException('A transcription is an HTTP answer.');
        }
        $response = $result->getObject();
        $this->throwOnHttpError($response);
        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $response->getStatusCode(), $response->getContent(false)));
        }

        $data = $response->toArray();
        if (!\is_string($data['text'] ?? null)) {
            throw new RuntimeException('A transcription without text.');
        }
        $converted = new TextResult($data['text']);

        $this->payloads->check('POST /audio/transcriptions', $data, new Assert\Collection(fields: [
            'usage' => [new Assert\NotNull(), new Assert\Collection(fields: [
                'cost' => [new Assert\NotNull(), new Assert\Type('number')],
            ], allowExtraFields: true)],
        ], allowExtraFields: true));
        $generation = $response->getHeaders(false)['x-generation-id'][0] ?? null;
        if (null === $generation) {
            $this->payloads->unexpected('POST /audio/transcriptions', 'no X-Generation-Id header in the answer.');
        }
        $usage = \is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $cost = $usage['cost'] ?? null;
        if (\is_int($cost) || \is_float($cost)) {
            $only = \is_array($options['provider'] ?? null) && \is_array($options['provider']['only'] ?? null) ? $options['provider']['only'] : [];
            $converted->getMetadata()->add(OpenRouterResultConverter::METADATA, [
                'cost' => (float) $cost,
                'provider' => \is_string($data['provider'] ?? null) ? $data['provider'] : (\is_string($only[0] ?? null) ? $only[0] : null),
                'generation' => $generation,
                'transcription' => true,
            ]);
        }

        return $converted;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }
}
