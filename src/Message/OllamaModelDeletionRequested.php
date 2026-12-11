<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Deletes an Ollama model no connector uses any more, once no turn may still be calling it (Connectors::
 * deleteUnusedModel()): sent again, a minute later, as long as a turn runs on a local model.
 */
#[AsMessage('async')]
final readonly class OllamaModelDeletionRequested
{
    public function __construct(public string $model)
    {
    }
}
