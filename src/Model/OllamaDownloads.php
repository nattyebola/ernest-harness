<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * How far the download of a connector's model went (bytes of the layer being downloaded), written by the worker at
 * most once a second and read by the admin section "Connectors", which polls while a download is pending. Cache data: lost, the
 * page shows the download without figures.
 */
final readonly class OllamaDownloads
{
    public function __construct(
        #[Target('downloads.cache')]
        private CacheItemPoolInterface $state,
    ) {
    }

    public function report(int $connectorId, int $completed, int $total): void
    {
        $this->state->save($this->state->getItem($this->key($connectorId))->set(['completed' => $completed, 'total' => $total]));
    }

    /**
     * @return array{completed: int, total: int}|null
     */
    public function progressOf(int $connectorId): ?array
    {
        $value = $this->state->getItem($this->key($connectorId))->get();

        return \is_array($value) && \is_int($value['completed'] ?? null) && \is_int($value['total'] ?? null) ? ['completed' => $value['completed'], 'total' => $value['total']] : null;
    }

    public function forget(int $connectorId): void
    {
        $this->state->deleteItem($this->key($connectorId));
    }

    private function key(int $connectorId): string
    {
        return 'ollama_download.'.$connectorId;
    }
}
