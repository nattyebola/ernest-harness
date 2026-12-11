<?php

declare(strict_types=1);

namespace App\Model;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Strict Ollama: a context that overflows the window becomes an error, never a silent loss.
 *
 * By default, Ollama truncates a request that is too long and, mid-generation, erases half of the context
 * ("context shift", n_keep = 4): system prompt and tool results vanish without anyone knowing
 * (real case: a year of salaries lost, answer switched to English). truncate:false then returns a 400 error,
 * shift:false stops the generation (done_reason "length").
 *
 * Workaround (debt M1): both keys must be at the top level of the /api/chat body, and the symfony/ai Ollama client
 * puts any unknown option under "options", where Ollama ignores them. So they are added here.
 */
#[AsDecorator('ollama.chat.client')]
final readonly class OllamaStrictContextClient implements HttpClientInterface
{
    public const array STRICT = ['truncate' => false, 'shift' => false];

    public function __construct(
        #[AutowireDecorated]
        private HttpClientInterface $client,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (str_ends_with($url, '/api/chat') && \is_string($options['body'] ?? null)) {
            /** @var array<string, mixed> $body */
            $body = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            // Same flags as symfony/ai (JsonBodyEncodingTrait): only the two added keys differ.
            $options['body'] = json_encode(self::STRICT + $body, \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
        }

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options));
    }
}
