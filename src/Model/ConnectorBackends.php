<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Whether the service behind a connector type can answer now: the two kinds of chat
 * connectors are used independently, so a harness without the ollama container, or without an OpenRouter key, keeps
 * the other one.
 *
 * - OpenRouter (and the voice connectors, served by its platform): an API key is set. Read once, from the environment:
 *   a key changed in .env.local needs the containers recreated anyway.
 * - Ollama: its API answers GET /api/version, asked at most every UP_TTL seconds (DOWN_TTL when it did not answer),
 *   the verdict shared by the site, the worker and the console (backends.cache). A short timeout: a page must not
 *   wait for a stopped Ollama.
 *
 * A connector whose service is down is unavailable like a connector turned off (ModelAvailability::isEnabled()).
 */
final readonly class ConnectorBackends
{
    public const int UP_TTL = 30;
    public const int DOWN_TTL = 10;
    private const float PROBE_TIMEOUT = 2.0;
    private const string OLLAMA_KEY = 'ollama_up';

    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $ollamaClient,
        #[Target('backends.cache')]
        private CacheItemPoolInterface $cache,
        #[Target('agent')]
        private LoggerInterface $logger,
        #[Autowire(env: 'OPENROUTER_API_KEY')]
        private string $openRouterKey = '',
    ) {
    }

    public function isUp(ConnectorType $type): bool
    {
        return match ($type) {
            ConnectorType::Ollama => $this->ollamaAnswers(),
            ConnectorType::OpenRouter, ConnectorType::Speech, ConnectorType::Transcription => '' !== $this->openRouterKey,
        };
    }

    private function ollamaAnswers(): bool
    {
        $item = $this->cache->getItem(self::OLLAMA_KEY);
        if ($item->isHit() && \is_bool($item->get())) {
            return $item->get();
        }

        try {
            $this->ollamaClient->request('GET', '/api/version', ['timeout' => self::PROBE_TIMEOUT, 'max_duration' => self::PROBE_TIMEOUT])->getContent();
            $up = true;
        } catch (ExceptionInterface $e) {
            $this->logger->info('Ollama unreachable (/api/version): '.$e->getMessage());
            $up = false;
        }
        $this->cache->save($item->set($up)->expiresAfter($up ? self::UP_TTL : self::DOWN_TTL));

        return $up;
    }
}
