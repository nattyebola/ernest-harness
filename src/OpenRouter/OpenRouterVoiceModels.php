<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Model\ConnectorType;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OpenRouter's speech and transcription models (GET /api/v1/audio/speech/models, /api/v1/audio/transcriptions/models:
 * public, with each provider's parameters, voices included), with their price (GET /api/v1/models?output_modalities=…,
 * the voice lists carry none), kept a day in the openrouter.cache pool like the chat catalogue (OpenRouterModelList).
 * A failed refresh keeps the previous list; without any list, the failure propagates. Prices are only shown: a
 * missing one never stops a choice.
 */
final readonly class OpenRouterVoiceModels
{
    public const int MAX_AGE = 86400;

    /** Seconds before a list kept after a failed refresh is asked again. */
    public const int RETRY_AFTER = 300;

    /** Providers' prices of one model, asked when it is chosen in the form: kept a short while, like the chat's. */
    public const int ENDPOINTS_MAX_AGE = 600;

    public function __construct(
        #[Target('openrouter.client')]
        private HttpClientInterface $client,
        #[Target('openrouter.cache')]
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private OpenRouterPayloads $payloads,
    ) {
    }

    /**
     * @return array<string, VoiceModel> by model id, in OpenRouter's order
     *
     * @throws ExceptionInterface when OpenRouter does not answer and no list was ever stored
     */
    public function all(ConnectorType $type): array
    {
        $prices = $this->prices($type);
        $models = [];
        $path = match ($type) {
            ConnectorType::Speech => 'audio/speech/models',
            ConnectorType::Transcription => 'audio/transcriptions/models',
            default => throw new \InvalidArgumentException(\sprintf('"%s" is not a voice type.', $type->value)),
        };
        foreach ($this->snapshot('voice.'.$type->value, 'v1/'.$path, 'GET /'.$path, self::MAX_AGE, VoiceModel::shape()) as $raw) {
            $model = VoiceModel::fromApi($raw, $prices);
            if ($model instanceof VoiceModel) {
                $models[$model->id] = $model;
            }
        }

        return $models;
    }

    /**
     * @throws ExceptionInterface when OpenRouter does not answer and no list was ever stored
     */
    public function find(ConnectorType $type, string $id): ?VoiceModel
    {
        return $this->all($type)[$id] ?? null;
    }

    /**
     * Each provider's price for this model (they differ: Voxtral transcribe costs 0.00005 to 0.000067 $ a second);
     * empty when the model is not in the list or OpenRouter does not answer.
     *
     * @return array<string, VoicePrice> by provider slug
     */
    public function providerPrices(ConnectorType $type, string $id): array
    {
        try {
            // Only a listed id reaches the URL: the id comes from the browser.
            if (!$this->find($type, $id) instanceof VoiceModel) {
                return [];
            }
            $endpoints = $this->snapshot('voice.endpoints.'.hash('xxh3', $id), 'v1/models/'.$id.'/endpoints', 'GET /models/{id}/endpoints', self::ENDPOINTS_MAX_AGE, $this->priceShape('tag'), 'endpoints');
        } catch (ExceptionInterface $e) {
            $this->logger->warning('OpenRouter voice model prices unavailable: {error}', ['error' => $e->getMessage()]);

            return [];
        }

        $prices = [];
        foreach ($endpoints as $endpoint) {
            $price = \is_string($endpoint['tag'] ?? null) && \is_array($endpoint['pricing'] ?? null) ? VoicePrice::fromApi($type, $endpoint['pricing']) : null;
            if ($price instanceof VoicePrice) {
                $prices[(string) $endpoint['tag']] = $price;
            }
        }

        return $prices;
    }

    /**
     * @return array<string, VoicePrice> by model id; empty when OpenRouter does not answer (prices are only shown)
     */
    private function prices(ConnectorType $type): array
    {
        try {
            $entries = $this->snapshot('voice.'.$type->value.'.prices', 'v1/models?output_modalities='.$type->value, 'GET /models', self::MAX_AGE, $this->priceShape('id'));
        } catch (ExceptionInterface $e) {
            $this->logger->warning('OpenRouter voice model prices unavailable: {error}', ['error' => $e->getMessage()]);

            return [];
        }

        $prices = [];
        foreach ($entries as $entry) {
            $price = \is_string($entry['id'] ?? null) && \is_array($entry['pricing'] ?? null) ? VoicePrice::fromApi($type, $entry['pricing']) : null;
            if ($price instanceof VoicePrice) {
                $prices[(string) $entry['id']] = $price;
            }
        }

        return $prices;
    }

    /**
     * What prices() and providerPrices() read of an entry: its name ("id" of a model, "tag" of a provider) and price.
     */
    private function priceShape(string $name): Assert\Collection
    {
        return new Assert\Collection(fields: [
            $name => [new Assert\NotNull(), new Assert\Type('string')],
            'pricing' => [new Assert\NotNull(), OpenRouterPricing::shape()],
        ], allowExtraFields: true);
    }

    /**
     * The entries of "data" (or of "data.<$field>"), from the pool while younger than $maxAge, else from OpenRouter;
     * the stored ones when OpenRouter fails. Fresh entries are checked against $shape (OpenRouterPayloads), said as
     * $source ("GET /models").
     *
     * @return list<array<mixed>>
     *
     * @throws ExceptionInterface when OpenRouter does not answer and nothing was ever stored
     */
    private function snapshot(string $key, string $url, string $source, int $maxAge, Constraint $shape, ?string $field = null): array
    {
        $item = $this->cache->getItem($key);
        $stored = $item->get();
        $valid = \is_array($stored) && \is_int($stored['fetched_at'] ?? null) && \is_array($stored['entries'] ?? null);
        if ($valid && $this->clock->now()->getTimestamp() - $stored['fetched_at'] < $maxAge) {
            return $this->entries($stored['entries']);
        }

        try {
            $data = $this->client->request('GET', $url)->toArray()['data'] ?? null;
        } catch (ExceptionInterface $e) {
            if (!$valid) {
                throw $e;
            }
            $this->logger->warning('OpenRouter refresh of {url} failed, keeping the previous list: {error}', ['url' => $url, 'error' => $e->getMessage()]);
            // Asked again in a few minutes, not at every page: the list is read by every conversation's page.
            $this->cache->save($item->set(['fetched_at' => $this->clock->now()->getTimestamp() - $maxAge + self::RETRY_AFTER, 'entries' => $stored['entries']]));

            return $this->entries($stored['entries']);
        }
        $list = null === $field ? $data : (\is_array($data) ? $data[$field] ?? null : null);
        if (\is_array($list)) {
            $this->payloads->checkEach($source, $list, $shape);
        } else {
            $this->payloads->unexpected($source, 'no "data'.(null === $field ? '' : '.'.$field).'" list in the answer.');
        }
        $entries = $this->entries($list);
        $this->cache->save($item->set(['fetched_at' => $this->clock->now()->getTimestamp(), 'entries' => $entries]));

        return $entries;
    }

    /**
     * @return list<array<mixed>>
     */
    private function entries(mixed $data): array
    {
        return \is_array($data) ? array_values(array_filter($data, \is_array(...))) : [];
    }
}
