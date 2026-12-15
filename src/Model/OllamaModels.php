<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function Symfony\Component\String\u;

/**
 * The models stored by the local Ollama (its disk, not its GPU: see OllamaMemory): list (/api/tags), download
 * (/api/pull, streamed), delete (/api/delete). Ollama keeps a layer as long as one model uses it: deleting a model frees
 * the layers no other model shares.
 */
final readonly class OllamaModels
{
    /**
     * Shape of an Ollama model name: "qwen3", "qwen3:0.6b", "user/model:tag", "hf.co/user/Repo-GGUF:Q4_K_M" (at most
     * three path segments). isValidName() adds the rule on the host.
     */
    public const string NAME_PATTERN = '#^[A-Za-z0-9][A-Za-z0-9._-]*(?:/[A-Za-z0-9][A-Za-z0-9._-]*){0,2}(?::[A-Za-z0-9][A-Za-z0-9._-]*)?$#';

    /**
     * The only registries a name may start with besides Ollama's own: the name becomes the URL of the registry
     * (OllamaRegistry, and Ollama's own /api/pull), so any other host would make them call an address an admin typed
     * (another container, the local network).
     */
    public const array HOSTS = ['hf.co', 'huggingface.co'];

    // A download sends a progress line every few hundred milliseconds; this long without one, it is stuck.
    private const int PULL_IDLE_TIMEOUT = 120;

    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $ollamaClient,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Checked before a name reaches Ollama's API or a registry. Any case is accepted: canonical() lowercases the names
     * of Ollama's registry; Hugging Face's repositories and quantizations keep their capitals, behind one of HOSTS.
     */
    public static function isValidName(string $name): bool
    {
        if (\strlen($name) > 200 || 1 !== preg_match(self::NAME_PATTERN, $name)) {
            return false;
        }
        $segments = explode('/', explode(':', $name, 2)[0]);

        return 3 !== \count($segments) || \in_array($segments[0], self::HOSTS, true);
    }

    /**
     * Ollama's own name for a model: "qwen3" is "qwen3:latest". Ollama's registry ignores the case
     * ("OpenLLM-France/Luciole:8B" is "openllm-france/luciole:8b"), so its names are lowercased: one name per model.
     */
    public static function canonical(string $name): string
    {
        if (3 !== \count(explode('/', explode(':', $name, 2)[0]))) {
            $name = u($name)->lower()->toString();
        }

        return str_contains((string) strrchr($name, '/') ?: $name, ':') ? $name : $name.':latest';
    }

    /**
     * Whether two names are one model for Ollama, which ignores the case of the names on its disk: it keeps the one the
     * model was first downloaded under ("qwen3:14b-q4_K_M"), whatever the case asked since.
     */
    public static function isSame(string $name, string $other): bool
    {
        return u($name)->ignoreCase()->equalsTo($other);
    }

    /**
     * @return array<string, array{size: int, tools: bool}>|null models on disk by name, or null if Ollama does not answer
     */
    public function stored(): ?array
    {
        try {
            $data = $this->ollamaClient->request('GET', '/api/tags')->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Ollama unreachable (/api/tags): '.$e->getMessage());

            return null;
        }

        $models = [];
        foreach (\is_array($data['models'] ?? null) ? $data['models'] : [] as $model) {
            if (\is_array($model) && \is_string($model['name'] ?? null)) {
                $capabilities = \is_array($model['capabilities'] ?? null) ? $model['capabilities'] : [];
                $models[$model['name']] = ['size' => \is_int($model['size'] ?? null) ? $model['size'] : 0, 'tools' => \in_array('tools', $capabilities, true)];
            }
        }

        return $models;
    }

    /**
     * Downloads a model, reporting each progress line. Returns once Ollama says "success".
     *
     * @param \Closure(int $completed, int $total): void $progress bytes of the layer being downloaded
     *
     * @throws \RuntimeException  Ollama refused or failed the download (unknown model, no space left…)
     * @throws ExceptionInterface Ollama unreachable, or silent for too long
     */
    public function pull(string $model, \Closure $progress): void
    {
        $response = $this->ollamaClient->request('POST', '/api/pull', [
            'json' => ['model' => $model, 'stream' => true],
            'timeout' => self::PULL_IDLE_TIMEOUT,
            // A big model on a slow line takes long: only silence stops it.
            'max_duration' => 0,
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException($this->errorOf($response) ?? \sprintf('Ollama answered %d.', $response->getStatusCode()));
        }

        $buffer = '';
        foreach ($this->ollamaClient->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();
            // NDJSON: one object per line; the last line may be incomplete until the next chunk.
            while (false !== ($end = strpos($buffer, "\n"))) {
                $line = trim(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);
                if ('' === $line) {
                    continue;
                }
                // json_decode(): one NDJSON line, which the HTTP client's toArray() cannot decode.
                $data = json_decode($line, true);
                if (!\is_array($data)) {
                    continue;
                }
                if (\is_string($data['error'] ?? null)) {
                    throw new \RuntimeException($data['error']);
                }
                if ('success' === ($data['status'] ?? null)) {
                    return;
                }
                if (\is_int($data['total'] ?? null) && $data['total'] > 0) {
                    $progress(\is_int($data['completed'] ?? null) ? $data['completed'] : 0, $data['total']);
                }
            }
        }

        throw new \RuntimeException('The download ended without success.');
    }

    /**
     * Removes a model from Ollama's disk (and from its GPU first). False when Ollama refused or is unreachable.
     */
    public function delete(string $model): bool
    {
        try {
            $this->ollamaClient->request('POST', '/api/generate', ['json' => ['model' => $model, 'keep_alive' => 0]])->getContent(false);
            $status = $this->ollamaClient->request('DELETE', '/api/delete', ['json' => ['model' => $model]])->getStatusCode();
        } catch (ExceptionInterface $e) {
            $this->logger->warning(\sprintf('Cannot delete the Ollama model %s: %s', $model, $e->getMessage()));

            return false;
        }
        $this->logger->info(\sprintf('Ollama model %s deleted (HTTP %d).', $model, $status));

        // 404: already gone.
        return 200 === $status || 404 === $status;
    }

    private function errorOf(ResponseInterface $response): ?string
    {
        try {
            $data = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            return null;
        }

        return \is_string($data['error'] ?? null) ? $data['error'] : null;
    }
}
