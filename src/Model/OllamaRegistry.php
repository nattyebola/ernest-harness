<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What a model weighs before it is downloaded: the size of its layers in its manifest, at Ollama's registry
 * (registry.ollama.ai: "qwen3:0.6b" is library/qwen3, tag 0.6b) or at the host its name starts with ("hf.co/…").
 */
final readonly class OllamaRegistry
{
    public function __construct(
        private HttpClientInterface $httpClient,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int|false|null bytes; false: no such model at the registry; null: the registry did not answer
     */
    public function sizeOf(string $model): int|false|null
    {
        if (!OllamaModels::isValidName($model)) {
            return false;
        }
        [$name, $tag] = explode(':', OllamaModels::canonical($model), 2);
        $segments = explode('/', $name);
        $host = 'registry.ollama.ai';
        if (3 === \count($segments)) {
            $host = array_shift($segments);
        } elseif (1 === \count($segments)) {
            array_unshift($segments, 'library');
        }

        try {
            $response = $this->httpClient->request('GET', \sprintf('https://%s/v2/%s/manifests/%s', $host, implode('/', $segments), $tag), [
                'headers' => ['Accept' => 'application/vnd.docker.distribution.manifest.v2+json'],
                'timeout' => 10,
                'max_duration' => 20,
            ]);
            if (404 === $response->getStatusCode()) {
                return false;
            }
            $manifest = $response->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning(\sprintf('Ollama registry unreachable for %s: %s', $model, $e->getMessage()));

            return null;
        }

        $size = 0;
        foreach (\is_array($manifest['layers'] ?? null) ? $manifest['layers'] : [] as $layer) {
            $size += \is_array($layer) && \is_int($layer['size'] ?? null) ? $layer['size'] : 0;
        }

        return $size > 0 ? $size : null;
    }
}
