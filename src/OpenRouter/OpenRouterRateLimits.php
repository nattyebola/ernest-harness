<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * Requests per minute allowed by OpenRouter, per model, learned from its 429 (RateLimitNotice): nothing tells the
 * limit before the first refusal. Kept a day in ratelimits.cache, shared by the site, the worker and the console,
 * then forgotten: a limit OpenRouter lifted (new accounts) is not applied forever, the next 429 teaches it again.
 *
 * reserve() books the next call's slot on a token bucket built from that limit (state in the same pool, behind a
 * Valkey lock): a small burst, then one call every few seconds, so that no 60-second window goes over the limit.
 * After a 429 the bucket starts again empty (reserveAfterRefusal()).
 */
final readonly class OpenRouterRateLimits
{
    public const int LEARNED_FOR = 86400;

    public function __construct(
        #[Target('ratelimits.cache')]
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public function learn(string $model, int $perMinute): void
    {
        $item = $this->cache->getItem($this->key($model));
        if ($item->get() !== $perMinute) {
            $this->logger->warning('OpenRouter limits {model} to {limit} requests a minute: calls now spaced out.', ['model' => $model, 'limit' => $perMinute]);
        }
        $this->cache->save($item->set($perMinute)->expiresAfter(self::LEARNED_FOR));
    }

    public function perMinute(string $model): ?int
    {
        $limit = $this->cache->getItem($this->key($model))->get();

        return \is_int($limit) ? $limit : null;
    }

    /**
     * Books a slot for one call to the model: seconds to wait before sending it (0 when no limit is known).
     */
    public function reserve(string $model): float
    {
        $limit = $this->perMinute($model);

        return null === $limit ? 0.0 : $this->limiter($model, $limit)->reserve()->getWaitDuration();
    }

    /**
     * After a 429 (OpenRouter says the minute is full): empties the model's bucket and books the retry's slot, so the
     * retry waits at least one spacing even when the 429 announces a shorter wait (otherwise sent again 1.1 s later
     * within the burst, refused a second time, then a minute lost). 0 when no limit is known.
     */
    public function reserveAfterRefusal(string $model): float
    {
        $limit = $this->perMinute($model);
        if (null === $limit) {
            return 0.0;
        }
        $limiter = $this->limiter($model, $limit);
        $limiter->reset();
        $limiter->reserve($this->burst($limit));

        return $limiter->reserve()->getWaitDuration();
    }

    private function limiter(string $model, int $limit): LimiterInterface
    {
        // At most burst + 60 / spacing <= limit calls in any minute. The bucket refills by whole seconds.
        $burst = $this->burst($limit);
        $spacing = (int) ceil(60 / max(1, $limit - $burst));
        $factory = new RateLimiterFactory(
            ['id' => 'openrouter', 'policy' => 'token_bucket', 'limit' => $burst, 'rate' => ['interval' => $spacing.' seconds', 'amount' => 1]],
            new CacheStorage($this->cache),
            $this->locks,
        );

        // The limit in the key: a new limit starts from a new bucket.
        return $factory->create(hash('xxh3', $model).'-'.$limit);
    }

    private function burst(int $limit): int
    {
        return max(1, intdiv($limit, 10));
    }

    private function key(string $model): string
    {
        return 'limit.'.hash('xxh3', $model);
    }
}
