<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Bounds OpenRouter's audio calls (speech, transcription), made while a page waits: PHP cuts a web request at 30 s
 * (max_execution_time), a fatal error that skips every "finally" (a lock stays taken, the call is never logged).
 * openrouter.client allows 300 s, for the worker's long answers; an audio call gets MAX_DURATION, so that a stalled
 * answer (OpenRouter may stop sending a chunk's audio) throws a transport error in time, which the
 * controllers answer with a 502.
 */
#[AsDecorator('openrouter.client')]
final class OpenRouterAudioClient implements HttpClientInterface
{
    use DecoratorTrait;

    // Seconds: a chunk of about 300 characters, or 60 s of recording, takes a few; leaves room under PHP's 30.
    public const float MAX_DURATION = 20.0;
    public const float IDLE_TIMEOUT = 10.0;

    public function __construct(
        #[AutowireDecorated]
        HttpClientInterface $client,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        // The bridge's speech client gives a full URL, our transcription client one relative to the base URI.
        if (preg_match('~(^|/)v1/audio/(speech|transcriptions)$~', (string) parse_url($url, \PHP_URL_PATH))) {
            $options = ['max_duration' => self::MAX_DURATION, 'timeout' => self::IDLE_TIMEOUT] + $options;
        }

        return $this->client->request($method, $url, $options);
    }
}
