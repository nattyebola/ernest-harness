<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What Ollama keeps in GPU memory: listing (/api/ps) and immediate unloading (keep_alive set to 0).
 *
 * Without an explicit unload, Ollama frees the VRAM after 5 minutes of inactivity (OLLAMA_KEEP_ALIVE).
 * Network errors are not propagated: turning a model off must not fail because Ollama is stopped.
 */
final readonly class OllamaMemory
{
    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $ollamaClient,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<string>|null loaded models, or null if Ollama does not answer
     */
    public function loadedModels(): ?array
    {
        try {
            $data = $this->ollamaClient->request('GET', '/api/ps')->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Ollama unreachable (/api/ps): '.$e->getMessage());

            return null;
        }

        $models = \is_array($data['models'] ?? null) ? $data['models'] : [];

        return array_values(array_filter(array_map(static fn (mixed $m): mixed => \is_array($m) ? $m['name'] ?? null : null, $models), is_string(...)));
    }

    /**
     * Bytes of VRAM the loaded models take; null if Ollama does not answer.
     */
    public function vramInUse(): ?int
    {
        try {
            $data = $this->ollamaClient->request('GET', '/api/ps')->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Ollama unreachable (/api/ps): '.$e->getMessage());

            return null;
        }

        $total = 0;
        foreach (\is_array($data['models'] ?? null) ? $data['models'] : [] as $model) {
            $total += \is_array($model) && \is_int($model['size_vram'] ?? null) ? $model['size_vram'] : 0;
        }

        return $total;
    }

    public function unload(string $model): void
    {
        try {
            // A generation without a prompt and keep_alive set to 0: Ollama unloads the model and frees the VRAM.
            $this->ollamaClient->request('POST', '/api/generate', ['json' => ['model' => $model, 'keep_alive' => 0]])->getContent();
            $this->logger->info(\sprintf('Model %s unloaded from the GPU.', $model));
        } catch (ExceptionInterface $e) {
            $this->logger->warning(\sprintf('Cannot unload %s: %s', $model, $e->getMessage()));
        }
    }
}
