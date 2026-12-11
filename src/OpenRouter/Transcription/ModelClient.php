<?php

declare(strict_types=1);

namespace App\OpenRouter\Transcription;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * Speech to text through OpenRouter (POST /api/v1/audio/transcriptions, JSON with the audio in base64), absent from
 * symfony/ai's OpenRouter bridge. Built like the bridge's Speech\ModelClient; OpenRouterPlatform routes a
 * TranscriptionModel here.
 *
 * Input: an Audio content, which the platform's contract normalizes into {input_audio: {data, format}}; the format,
 * a MIME type there ("audio/webm;codecs=opus"), becomes the short name OpenRouter expects ("webm").
 * Options: "language" (ISO-639-1), "provider" (routing, as for the other connectors).
 */
final readonly class ModelClient implements ModelClientInterface
{
    public function __construct(
        #[Autowire(service: 'openrouter.client')]
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'OPENROUTER_API_KEY')]
        #[\SensitiveParameter]
        private string $apiKey,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof TranscriptionModel;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        $audio = \is_array($payload) && \is_array($payload['input_audio'] ?? null) ? $payload['input_audio'] : null;
        if (null === $audio || !\is_string($audio['data'] ?? null) || !\is_string($audio['format'] ?? null)) {
            throw new InvalidArgumentException('The payload must be an audio content.');
        }

        $body = [
            'model' => $model->getName(),
            'input_audio' => ['data' => $audio['data'], 'format' => self::format($audio['format'])],
        ];
        foreach (['language', 'provider'] as $option) {
            if (isset($options[$option])) {
                $body[$option] = $options[$option];
            }
        }

        // Relative URL: openrouter.client carries the base URI (https://openrouter.ai/api/) and the rate limit.
        return new RawHttpResult($this->httpClient->request('POST', 'v1/audio/transcriptions', [
            'auth_bearer' => $this->apiKey,
            'json' => $body,
        ]));
    }

    /**
     * "audio/webm;codecs=opus" → "webm", "audio/mpeg" → "mp3", "audio/mp4" → "mp4"; a short name stays as it is.
     */
    public static function format(string $format): string
    {
        $subtype = u($format)->before(';')->trim()->lower()->toString();
        $subtype = str_contains($subtype, '/') ? explode('/', $subtype, 2)[1] : $subtype;

        return match ($subtype) {
            'mpeg' => 'mp3',
            'x-wav', 'wave' => 'wav',
            'x-m4a' => 'm4a',
            default => $subtype,
        };
    }
}
