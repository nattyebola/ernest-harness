<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Keeps the model calls to OpenRouter under its rate limit, for every caller (chat turns, evals, console).
 *
 * Before a call: waits for its slot (OpenRouterRateLimits), once a limit is known for the model. On a 429: learns the
 * limit it announces, empties the bucket, waits (Retry-After, X-RateLimit-Reset, else a minute; at least the retry's
 * slot) and sends the same call again, at most MAX_RETRIES times. A 429 is a call OpenRouter did not process nor bill: sending it again is not retrying a turn.
 * Past the retries, or for a wait over MAX_WAIT (a daily cap), the 429 goes on to symfony/ai, which throws
 * RateLimitExceededException.
 *
 * Built like the framework's RetryableHttpClient (AsyncResponse: symfony/ai wraps this client in an
 * EventSourceHttpClient, which forbids reading the response in request()), but the waits are blocking sleeps of the
 * clock: the harness never sends two model calls at once, and tests do not sleep. A stop request is seen
 * once the wait is over. Only POST requests naming a model are concerned (the admin's GETs pass through). A 429 sent
 * inside a stream that already started (an SSE error chunk after a 200) is not caught here.
 */
#[AsDecorator('openrouter.client')]
final class OpenRouterRateLimitedClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public const int MAX_RETRIES = 3;
    // Seconds.
    public const int DEFAULT_WAIT = 60;
    public const int MAX_WAIT = 120;

    public function __construct(
        #[AutowireDecorated]
        HttpClientInterface $client,
        private readonly OpenRouterRateLimits $limits,
        private readonly ClockInterface $clock,
        #[Target('agent')]
        private readonly LoggerInterface $logger,
        private readonly OpenRouterPayloads $payloads,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $model = 'POST' === $method ? $this->modelOf($options) : null;
        if (null === $model) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        $this->waitForSlot($model);
        $retries = 0;
        // While a 429 is being read: its first chunk and its body so far.
        $first = null;
        $content = '';

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, $options, $model, &$retries, &$first, &$content): \Generator {
            if ($context->getInfo('canceled') || $chunk->isTimeout() || null !== $chunk->getInformationalStatus()) {
                yield $chunk;

                return;
            }
            if (!$first instanceof ChunkInterface) {
                if ($chunk->isFirst() && 429 === $context->getStatusCode()) {
                    $first = $chunk;
                    $content = '';
                } else {
                    yield $chunk;
                }

                return;
            }
            if (!$chunk->isLast()) {
                $content .= $chunk->getContent();

                return;
            }

            $notice = RateLimitNotice::from($context->getHeaders(), $content, $this->clock->now());
            if (null !== $notice->perMinute) {
                $this->limits->learn($model, $notice->perMinute);
            } elseif (null === $notice->wait) {
                // Neither a limit nor a wait (read from headers, else from the English text of the message).
                // A wait without a limit is normal: a daily cap has no per-minute limit.
                $this->payloads->unexpected('429', 'neither a per-minute limit nor a wait readable in the refusal of a call to {model}: {message}', ['model' => $model, 'message' => $notice->message]);
            }
            $wait = $notice->wait ?? self::DEFAULT_WAIT;
            if ($retries >= self::MAX_RETRIES || $wait > self::MAX_WAIT) {
                $this->logger->error('OpenRouter refused a call to {model} (429), given up after {retries} retries: {message}', ['model' => $model, 'retries' => $retries, 'wait' => $wait, 'message' => $notice->message]);
                // The 429 as it came, for symfony/ai to read.
                yield $first;
                if ('' !== $content) {
                    yield $context->createChunk($content);
                }
                yield $chunk;

                return;
            }

            // The retry's slot is booked now, on an emptied bucket: it leaves after the longer of both waits.
            $wait = max($wait, $this->limits->reserveAfterRefusal($model));
            $this->logger->warning('OpenRouter refused a call to {model} (429): sent again in {wait} s. {message}', ['model' => $model, 'wait' => round($wait, 1), 'message' => $notice->message]);
            ++$retries;
            $first = null;
            $context->getResponse()->cancel();
            $this->clock->sleep($wait);
            $context->replaceRequest($method, $url, $options);
        });
    }

    private function waitForSlot(string $model): void
    {
        $wait = $this->limits->reserve($model);
        if ($wait > 0) {
            $this->clock->sleep($wait);
        }
    }

    /**
     * The model named in the JSON body (symfony/ai sends it encoded in "body").
     *
     * @param array<string, mixed> $options
     */
    private function modelOf(array $options): ?string
    {
        $body = $options['json'] ?? $options['body'] ?? null;
        if (\is_string($body)) {
            $body = json_decode($body, true);
        }

        return \is_array($body) && \is_string($body['model'] ?? null) && '' !== $body['model'] ? $body['model'] : null;
    }
}
