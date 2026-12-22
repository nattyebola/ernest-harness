<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Connector;
use App\Message\OllamaPullRequested;
use App\Model\Connectors;
use App\Model\OllamaDownloads;
use App\Model\OllamaModels;
use App\Repository\ConnectorRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Downloads an Ollama connector's new model, then switches the connector to it and deletes the model it replaces when
 * no other connector uses it (download first, so the connector keeps working meanwhile).
 * A model that cannot use tools is refused (the terminal sends run_command) and deleted again.
 *
 * Never throws: a failed download is shown in the admin section "Connectors" (Connector::$failure), Messenger has nothing to retry.
 */
#[AsMessageHandler]
final readonly class OllamaPullHandler
{
    // The page polls every few seconds: more writes would only load the database.
    private const float REPORT_EVERY_SECONDS = 1.0;

    public function __construct(
        private ConnectorRepository $connectors,
        private Connectors $actions,
        private EntityManagerInterface $entityManager,
        private OllamaModels $models,
        private OllamaDownloads $downloads,
        private ClockInterface $clock,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(OllamaPullRequested $message): void
    {
        // Deleted, or another model chosen before the worker got here: nothing to download.
        if (!$this->stillWanted($message) instanceof Connector) {
            return;
        }

        $this->logger->info(\sprintf('Downloading the Ollama model %s (connector %d).', $message->model, $message->connectorId));
        $last = 0.0;
        try {
            $this->models->pull($message->model, function (int $completed, int $total) use ($message, &$last): void {
                $now = (float) $this->clock->now()->format('U.u');
                if ($now - $last >= self::REPORT_EVERY_SECONDS || $completed >= $total) {
                    $this->downloads->report($message->connectorId, $completed, $total);
                    $last = $now;
                }
            });
        } catch (\RuntimeException|ExceptionInterface $e) {
            $this->logger->warning(\sprintf('Download of the Ollama model %s failed: %s', $message->model, $e->getMessage()));
            $this->settle($message, null, $e->getMessage());

            return;
        } finally {
            $this->downloads->forget($message->connectorId);
        }

        $stored = array_find($this->models->stored() ?? [], static fn (array $model, string $name): bool => OllamaModels::isSame($name, $message->model));
        if (!($stored['tools'] ?? true)) {
            $this->settle($message, null, Connector::NO_TOOLS);
            $this->actions->deleteUnusedModel($message->model);

            return;
        }

        // Read before the switch: the model it replaces.
        $replaced = $this->stillWanted($message)?->getModel();
        if (!$this->settle($message, $message->model, null)) {
            // Deleted, cancelled or given another name during the download: what was downloaded goes, if unused.
            $this->actions->deleteUnusedModel($message->model);

            return;
        }
        $this->logger->info(\sprintf('Connector %d now uses the Ollama model %s.', $message->connectorId, $message->model));
        if (null !== $replaced && !OllamaModels::isSame($replaced, $message->model)) {
            $this->actions->deleteUnusedModel($replaced);
        }
    }

    /**
     * Ends the download in one conditional UPDATE, only if the connector still waits for this model: a cancel or a
     * deletion made on the site meanwhile (even between a read and a write here) wins. True when it applied.
     *
     * @param string|null $model   the connector's new model; null: it keeps its own
     * @param string|null $failure why it failed; null: no failure
     */
    private function settle(OllamaPullRequested $message, ?string $model, ?string $failure): bool
    {
        $query = $this->entityManager->createQueryBuilder()
            ->update(Connector::class, 'c')
            ->set('c.pendingModel', ':none')
            ->set('c.failure', ':failure')
            ->set('c.updatedAt', ':now')
            ->where('c.id = :id')
            ->andWhere('c.pendingModel = :model')
            ->setParameter('none', null)
            ->setParameter('failure', $failure)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('id', $message->connectorId)
            ->setParameter('model', $message->model);
        if (null !== $model) {
            $query->set('c.model', ':model');
        }
        $applied = 1 === $query->getQuery()->execute();
        $this->entityManager->clear();

        return $applied;
    }

    /**
     * The connector, read afresh (the site changes it while the worker downloads), when it still waits for this model.
     *
     * @phpstan-impure
     */
    private function stillWanted(OllamaPullRequested $message): ?Connector
    {
        $this->entityManager->clear();
        $connector = $this->connectors->find($message->connectorId);

        return $connector?->getPendingModel() === $message->model ? $connector : null;
    }
}
