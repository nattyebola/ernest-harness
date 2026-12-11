<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The OpenRouter account's balance for the admin page, kept 5 minutes (openrouter.cache): two small requests that
 * need not run on every re-render of the page.
 */
final readonly class OpenRouterAccount
{
    public const int MAX_AGE = 300;

    private const string KEY = 'balance';

    public function __construct(
        #[Target('openrouter.client')]
        private HttpClientInterface $client,
        #[Target('openrouter.cache')]
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private OpenRouterPayloads $payloads,
        #[Autowire(env: 'OPENROUTER_API_KEY')]
        private string $apiKey = '',
    ) {
    }

    /**
     * Null: no API key, or OpenRouter did not answer (nothing is stored then).
     */
    public function balance(): ?OpenRouterBalance
    {
        if ('' === $this->apiKey) {
            return null;
        }

        $item = $this->cache->getItem(self::KEY);
        $stored = $item->get();
        if (\is_array($stored) && \is_int($stored['fetched_at'] ?? null) && $stored['balance'] instanceof OpenRouterBalance
            && $this->clock->now()->getTimestamp() - $stored['fetched_at'] < self::MAX_AGE) {
            return $stored['balance'];
        }

        try {
            $credits = $this->data('v1/credits');
            $key = $this->data('v1/key');
        } catch (ExceptionInterface) {
            return null;
        }
        $number = [new Assert\NotNull(), new Assert\Type('number')];
        $this->payloads->check('GET /credits', $credits, new Assert\Collection(fields: ['total_credits' => $number, 'total_usage' => $number], allowExtraFields: true));
        // The key's limit is null when it has none.
        $this->payloads->check('GET /key', $key, new Assert\Collection(fields: [
            'usage_monthly' => $number,
            'limit' => new Assert\Type('number'),
            'limit_remaining' => new Assert\Type('number'),
        ], allowExtraFields: true));
        $balance = new OpenRouterBalance(
            totalCredits: $this->number($credits['total_credits'] ?? null) ?? 0.0,
            totalUsage: $this->number($credits['total_usage'] ?? null) ?? 0.0,
            keyMonthlyUsage: $this->number($key['usage_monthly'] ?? null),
            keyLimit: $this->number($key['limit'] ?? null),
            keyLimitRemaining: $this->number($key['limit_remaining'] ?? null),
        );
        $this->cache->save($item->set(['fetched_at' => $this->clock->now()->getTimestamp(), 'balance' => $balance]));

        return $balance;
    }

    /**
     * Next balance() asks OpenRouter again.
     */
    public function forget(): void
    {
        $this->cache->deleteItem(self::KEY);
    }

    /**
     * @return array<mixed>
     *
     * @throws ExceptionInterface
     */
    private function data(string $path): array
    {
        $data = $this->client->request('GET', $path, ['auth_bearer' => $this->apiKey])->toArray()['data'] ?? [];

        return \is_array($data) ? $data : [];
    }

    private function number(mixed $value): ?float
    {
        return \is_int($value) || \is_float($value) ? (float) $value : null;
    }
}
