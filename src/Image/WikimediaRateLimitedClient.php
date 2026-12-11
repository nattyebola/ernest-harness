<?php

declare(strict_types=1);

namespace App\Image;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Keeps the requests to Wikipedia's and Wikidata's APIs (wikimedia.client: WikipediaImages, and the model's wikipedia
 * command through App\Wikipedia\WikipediaArticles) under Wikimedia's rate limit, for every worker: a turn naming six
 * subjects sends about ten requests in two seconds, enough for some of them to get 429s.
 *
 * Before a request: waits for its slot on the "wikimedia" limiter (config/packages/rate_limiter.yaml; Wikimedia
 * announces no limit, so the bucket is configured, not learned as OpenRouter's). On a 429: waits (Retry-After, else
 * DEFAULT_WAIT; at least the retry's slot) and sends the same request again, at most MAX_RETRIES times; past them, or
 * for a wait over MAX_WAIT, the 429 goes on to the caller, which throws: BankImages queues the subject for later
 * (BankImagesRequested), the wikipedia command tells the model to try again later.
 *
 * Built like OpenRouterRateLimitedClient (AsyncResponse, blocking sleeps of the clock: only the worker calls Wikimedia,
 * one subject at a time; tests do not sleep).
 */
#[AsDecorator('wikimedia.client')]
final class WikimediaRateLimitedClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public const int MAX_RETRIES = 2;
    // Seconds.
    public const int DEFAULT_WAIT = 5;
    public const int MAX_WAIT = 30;

    public function __construct(
        #[AutowireDecorated]
        HttpClientInterface $client,
        #[Target('wikimedia')]
        private readonly RateLimiterFactoryInterface $limiter,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->sleep($this->slot());
        $retries = 0;

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, $options, &$retries): \Generator {
            if ($context->getInfo('canceled') || $chunk->isTimeout() || null !== $chunk->getInformationalStatus()
                || !$chunk->isFirst() || 429 !== $context->getStatusCode()) {
                yield $chunk;

                return;
            }

            $wait = $this->retryAfter($context->getHeaders()) ?? self::DEFAULT_WAIT;
            if ($retries >= self::MAX_RETRIES || $wait > self::MAX_WAIT) {
                $this->logger->warning('Wikimedia refused {url} (429), given up after {retries} retries.', ['url' => $url, 'retries' => $retries, 'wait' => $wait]);
                // The 429 as it comes, for the caller to throw.
                yield $chunk;
                $context->passthru();

                return;
            }

            // The retry takes a slot too: it leaves after the longer of both waits.
            $wait = max($wait, $this->slot());
            $this->logger->info('Wikimedia refused {url} (429): sent again in {wait} s.', ['url' => $url, 'wait' => round($wait, 1)]);
            ++$retries;
            $context->getResponse()->cancel();
            $this->sleep($wait);
            $context->replaceRequest($method, $url, $options);
        });
    }

    /** Books the next request's slot: seconds to wait before sending it. */
    private function slot(): float
    {
        return $this->limiter->create('wikimedia')->reserve()->getWaitDuration();
    }

    private function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            $this->clock->sleep($seconds);
        }
    }

    /**
     * Seconds Retry-After asks for (a number of seconds or an HTTP date), null when it is absent or unreadable.
     * The same reading as OpenRouter's RateLimitNotice::wait(), without its X-RateLimit-Reset.
     *
     * @param array<mixed> $headers lower-cased names, each with its list of values, as Symfony's HttpClient gives them
     */
    private function retryAfter(array $headers): ?float
    {
        $values = $headers['retry-after'] ?? null;
        $value = \is_array($values) && \is_string($values[0] ?? null) ? trim($values[0]) : '';
        if (ctype_digit($value)) {
            return (float) $value;
        }
        $at = '' === $value ? false : \DateTimeImmutable::createFromFormat(\DATE_RFC7231, $value);

        return false === $at ? null : max(0.0, (float) ($at->getTimestamp() - $this->clock->now()->getTimestamp()));
    }
}
