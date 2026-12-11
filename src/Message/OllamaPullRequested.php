<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Download of an Ollama connector's new model (Connectors::download()), run by the worker (transport "async", like the
 * turns: no container of its own; a turn waits for the download in progress).
 */
#[AsMessage('async')]
final readonly class OllamaPullRequested
{
    public function __construct(
        public int $connectorId,
        public string $model,
    ) {
    }
}
