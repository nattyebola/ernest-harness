<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OllamaModelDeletionRequested;
use App\Model\Connectors;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A deletion put off while turns ran on local models: tried again, with the same checks (a connector may have taken
 * the model back meanwhile, and a turn may still run).
 */
#[AsMessageHandler]
final readonly class OllamaModelDeletionHandler
{
    public function __construct(private Connectors $connectors)
    {
    }

    public function __invoke(OllamaModelDeletionRequested $message): void
    {
        $this->connectors->deleteUnusedModel($message->model);
    }
}
