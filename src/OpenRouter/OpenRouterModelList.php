<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The OpenRouter model catalogue, read from its API (GET /api/v1/models) and kept in Valkey for a day,
 * shared by the site and the worker (openrouter.cache pool); the providers of a model (or of a page of models) on
 * demand, kept 10 minutes.
 *
 * The raw API entries are stored, not our objects: a new field read later needs no cache migration.
 * When a refresh fails, the previous list is kept (a stale price beats a broken chat); without any list, the
 * failure propagates.
 */
final readonly class OpenRouterModelList
{
    public const int MAX_AGE = 86400;

    /** Providers' uptime, latency and throughput move fast: kept for a short while only. */
    public const int ENDPOINTS_MAX_AGE = 600;

    private const string KEY = 'models';

    public function __construct(
        #[Target('openrouter.client')]
        private HttpClientInterface $client,
        #[Target('openrouter.cache')]
        private CacheItemPoolInterface $cache,
        private DenormalizerInterface $denormalizer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private OpenRouterPayloads $payloads,
        // Optional for the catalogue; it adds latency and throughput to the providers.
        #[Autowire(env: 'OPENROUTER_API_KEY')]
        private string $apiKey = '',
    ) {
    }

    /**
     * @return array<string, OpenRouterModel> by model id
     */
    public function all(): array
    {
        return array_map($this->toModel(...), $this->snapshot());
    }

    /**
     * Exact id only: variants (":free") and options ("?…") are resolved by the caller.
     */
    public function find(string $id): ?OpenRouterModel
    {
        $raw = $this->snapshot()[$id] ?? null;

        return null === $raw ? null : $this->toModel($raw);
    }

    /**
     * When the stored list was fetched; null: never.
     */
    public function fetchedAt(): ?\DateTimeImmutable
    {
        $stored = $this->stored();

        return null === $stored ? null : new \DateTimeImmutable('@'.$stored['fetched_at']);
    }

    /**
     * Fetches the catalogue now, whatever the age of the stored one.
     *
     * @return array<string, array<string, mixed>> raw entries by model id
     *
     * @throws ExceptionInterface
     */
    public function refresh(): array
    {
        $data = $this->client->request('GET', 'v1/models', $this->options())->toArray()['data'] ?? null;
        if (\is_array($data)) {
            $this->payloads->checkEach('GET /models', $data, OpenRouterModel::shape());
        } else {
            $this->payloads->unexpected('GET /models', 'no "data" list in the answer.');
        }
        $models = [];
        foreach (\is_array($data) ? $data : [] as $entry) {
            if (\is_array($entry) && \is_string($entry['id'] ?? null)) {
                /** @var array<string, mixed> $model */
                $model = $entry;
                $models[$entry['id']] = $model;
            }
        }

        $this->cache->save($this->cache->getItem(self::KEY)->set(['fetched_at' => $this->clock->now()->getTimestamp(), 'models' => $models]));

        return $models;
    }

    /**
     * The providers serving a model of the catalogue, cheapest first.
     *
     * @return list<OpenRouterEndpoint>
     *
     * @throws \InvalidArgumentException when the model is not in the catalogue
     * @throws ExceptionInterface        when OpenRouter does not answer (nothing is stored then)
     */
    public function endpoints(string $id): array
    {
        // Only a catalogue id reaches the URL: the id comes from the browser.
        if (!$this->find($id) instanceof OpenRouterModel) {
            throw new \InvalidArgumentException(\sprintf('Model "%s" not in the OpenRouter catalogue.', $id));
        }

        $raws = $this->storedEndpoints($id);
        if (null === $raws) {
            $raws = $this->store($id, $this->client->request('GET', 'v1/models/'.$id.'/endpoints', $this->options()));
            $this->payloads->checkEach('GET /models/{id}/endpoints', $raws, OpenRouterEndpoint::shape());
        }

        return $this->toEndpoints($raws);
    }

    /**
     * The providers of several models of the catalogue, asked of OpenRouter all at once (the admin page "OpenRouter"
     * asks for the whole catalogue's); a model OpenRouter did not answer for, or not in the catalogue, is left out.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<OpenRouterEndpoint>> by model id, cheapest provider first
     *
     * @throws ExceptionInterface when there is no catalogue at all
     */
    public function endpointsOf(array $ids): array
    {
        // Only catalogue ids reach the URLs.
        $catalogue = $this->snapshot();
        $keys = [];
        foreach ($ids as $id) {
            if (isset($catalogue[$id])) {
                $keys[$this->endpointsKey($id)] = $id;
            }
        }
        $raws = [];
        $responses = [];
        // One read for them all: the whole catalogue's providers are asked at each render of the admin page.
        foreach ($this->cache->getItems(array_keys($keys)) as $item) {
            // PSR-6 types the items loosely.
            \assert($item instanceof CacheItemInterface);
            $id = $keys[$item->getKey()];
            $stored = $this->fresh($item->get());
            if (null !== $stored) {
                $raws[$id] = $stored;
            } else {
                // Not read yet: HttpClient sends them together, then each is read in turn.
                $responses[$id] = $this->client->request('GET', 'v1/models/'.$id.'/endpoints', $this->options());
            }
        }
        // The providers just fetched, checked together: one warning per field for the whole catalogue.
        $fetched = [];
        foreach ($responses as $id => $response) {
            try {
                $raws[$id] = $fetched[] = $this->store($id, $response);
            } catch (ExceptionInterface $e) {
                $this->logger->warning('OpenRouter did not give the providers of {model}: {error}', ['model' => $id, 'error' => $e->getMessage()]);
            }
        }
        if ([] !== $fetched) {
            $this->payloads->checkEach('GET /models/{id}/endpoints', array_merge(...$fetched), OpenRouterEndpoint::shape());
        }

        return array_map($this->toEndpoints(...), $raws);
    }

    /**
     * @return list<mixed>|null null: none stored, or stored too long ago
     */
    private function storedEndpoints(string $id): ?array
    {
        return $this->fresh($this->cache->getItem($this->endpointsKey($id))->get());
    }

    /**
     * @return list<mixed>|null null: not a stored list of providers, or stored too long ago
     */
    private function fresh(mixed $stored): ?array
    {
        return \is_array($stored) && \is_int($stored['fetched_at'] ?? null) && \is_array($stored['endpoints'] ?? null)
            && $this->clock->now()->getTimestamp() - $stored['fetched_at'] < self::ENDPOINTS_MAX_AGE
            ? array_values($stored['endpoints']) : null;
    }

    /**
     * @return list<mixed>
     *
     * @throws ExceptionInterface when OpenRouter does not answer (nothing is stored then)
     */
    private function store(string $id, ResponseInterface $response): array
    {
        $data = $response->toArray()['data'] ?? [];
        $raws = \is_array($data) && \is_array($data['endpoints'] ?? null) ? array_values($data['endpoints']) : null;
        if (null === $raws) {
            $this->payloads->unexpected('GET /models/{id}/endpoints', 'no "data.endpoints" list in the answer for {model}.', ['model' => $id]);
            $raws = [];
        }
        $this->cache->save($this->cache->getItem($this->endpointsKey($id))->set(['fetched_at' => $this->clock->now()->getTimestamp(), 'endpoints' => $raws]));

        return $raws;
    }

    private function endpointsKey(string $id): string
    {
        return 'endpoints.'.hash('xxh3', $id);
    }

    /**
     * @param list<mixed> $raws
     *
     * @return list<OpenRouterEndpoint> cheapest first
     */
    private function toEndpoints(array $raws): array
    {
        $endpoints = [];
        foreach ($raws as $raw) {
            if (\is_array($raw)) {
                $endpoints[] = $this->denormalizer->denormalize($raw, OpenRouterEndpoint::class, 'json');
            }
        }
        usort($endpoints, static fn (OpenRouterEndpoint $a, OpenRouterEndpoint $b): int => $a->pricing->promptPerMillion() <=> $b->pricing->promptPerMillion());

        return $endpoints;
    }

    /**
     * Context window of a model as OpenRouter gives it: the smallest of these providers' (a connector's pinned ones),
     * otherwise the model's own (its top provider). Null: unknown to OpenRouter, or OpenRouter unreachable.
     *
     * @param list<string> $providers
     */
    public function contextWindow(string $model, array $providers): ?int
    {
        if ([] !== $providers) {
            $windows = [];
            try {
                foreach ($this->endpoints($model) as $endpoint) {
                    if (null !== $endpoint->contextLength && \in_array($endpoint->tag, $providers, true)) {
                        $windows[] = $endpoint->contextLength;
                    }
                }
            } catch (ExceptionInterface|\InvalidArgumentException) {
                // The providers' list unreachable: the model's own window (the catalogue is kept a day), never the
                // harness's small default, which would compact a turn of a large model for nothing.
            }
            if ([] !== $windows) {
                return min($windows);
            }
        }

        try {
            return $this->find($model)?->contextLength;
        } catch (ExceptionInterface|\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Refuses a model or provider that cannot serve the terminal (it sends run_command: tools are required).
     *
     * @throws \InvalidArgumentException when the model or the provider cannot serve the terminal
     * @throws ExceptionInterface        when OpenRouter does not answer
     */
    public function assertServesTheTerminal(string $model, string $provider): void
    {
        if (!($this->find($model)?->suitsTheTerminal() ?? false)) {
            throw new \InvalidArgumentException(\sprintf('Model "%s" cannot serve the terminal (not in the catalogue, or no tools).', $model));
        }
        $endpoint = array_find($this->endpoints($model), static fn (OpenRouterEndpoint $endpoint): bool => $endpoint->tag === $provider);
        if (null === $endpoint || !$endpoint->supports('tools')) {
            throw new \InvalidArgumentException(\sprintf('Provider "%s" does not serve "%s" with tools.', $provider, $model));
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function snapshot(): array
    {
        $stored = $this->stored();
        if (null === $stored) {
            return $this->refresh();
        }
        if ($this->clock->now()->getTimestamp() - $stored['fetched_at'] < self::MAX_AGE) {
            return $stored['models'];
        }

        try {
            return $this->refresh();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('OpenRouter catalogue refresh failed, keeping the previous list: {error}', ['error' => $e->getMessage()]);

            return $stored['models'];
        }
    }

    /**
     * @return array{fetched_at: int, models: array<string, array<string, mixed>>}|null
     */
    private function stored(): ?array
    {
        $stored = $this->cache->getItem(self::KEY)->get();
        if (!\is_array($stored) || !\is_int($stored['fetched_at'] ?? null) || !\is_array($stored['models'] ?? null)) {
            return null;
        }

        /** @var array{fetched_at: int, models: array<string, array<string, mixed>>} $valid */
        $valid = $stored;

        return $valid;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return '' === $this->apiKey ? [] : ['auth_bearer' => $this->apiKey];
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function toModel(array $raw): OpenRouterModel
    {
        // "json": only then does the Serializer accept an integer for a float (OpenRouter sends 50, 100…).
        return $this->denormalizer->denormalize($raw, OpenRouterModel::class, 'json');
    }
}
