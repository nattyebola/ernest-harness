<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Connector;
use App\Entity\EvalSeries;
use App\Entity\User;
use App\Message\OllamaModelDeletionRequested;
use App\Message\OllamaPullRequested;
use App\OpenRouter\OpenRouterModelList;
use App\Repository\ConnectorRepository;
use App\Repository\ConversationRepository;
use App\Repository\EvalSeriesRepository;
use App\Repository\TurnRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

use function Symfony\Component\String\u;

/**
 * What an admin does with the connectors (admin section "Connectors"): add one, choose its model (OpenRouter: at once; Ollama: a
 * download in the worker), delete it, and delete the Ollama models no connector uses any more (space taken back).
 */
final readonly class Connectors
{
    /** rename() refused a pseudonym over Connector::PSEUDONYM_LENGTH characters. */
    public const string PSEUDONYM_TOO_LONG = 'too_long';

    /** rename() refused a pseudonym another chat connector already has. */
    public const string PSEUDONYM_TAKEN = 'taken';

    /** How long a model deletion waits for the turns on local models to end, each time. */
    public const int DELETION_DELAY_MS = 60_000;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private OpenRouterModelList $openRouter,
        private ConversationRepository $conversations,
        private ClockInterface $clock,
        private ConnectorRepository $connectors,
        private OllamaModels $ollama,
        private MessageBusInterface $bus,
        private OllamaFit $fit,
        private EvalSeriesRepository $evalSeries,
        private TurnRepository $turns,
    ) {
    }

    /**
     * A new connector, without a model yet: it is offered to nobody until one is chosen.
     */
    public function add(ConnectorType $type, string $by): Connector
    {
        $connector = new Connector($type, $this->clock->now(), $by);
        $this->entityManager->persist($connector);
        $this->entityManager->flush();

        return $connector;
    }

    /**
     * Pins an OpenRouter connector on one provider of one model, for every conversation from its next model call.
     *
     * @throws \InvalidArgumentException when the connector is not OpenRouter's, or the model or provider cannot serve
     *                                   the terminal
     * @throws ExceptionInterface        when OpenRouter does not answer
     */
    public function chooseOpenRouter(Connector $connector, string $model, string $provider, string $by): void
    {
        if (ConnectorType::OpenRouter !== $connector->getType()) {
            throw new \InvalidArgumentException('Not an OpenRouter connector.');
        }
        $this->openRouter->assertServesTheTerminal($model, $provider);

        $connector->choose($model, [$provider], $this->clock->now(), $by);
        $this->entityManager->flush();
    }

    /**
     * Queues the download of an Ollama connector's model (OllamaPullHandler, in the worker) if it fits alone in the
     * VRAM Ollama may use (OllamaFit); the connector keeps its current model until the
     * download succeeds. Nothing happens for the model it already has.
     *
     * @return VramCheck why it was refused, or that it was queued (allows())
     *
     * @throws \InvalidArgumentException when the connector is not Ollama's, or the name is not a valid Ollama name
     */
    public function download(Connector $connector, string $model, string $by): VramCheck
    {
        if (ConnectorType::Ollama !== $connector->getType()) {
            throw new \InvalidArgumentException('Not an Ollama connector.');
        }
        if (!OllamaModels::isValidName($model)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an Ollama model name.', $model));
        }
        $model = OllamaModels::canonical($model);
        if (OllamaModels::isSame($model, $connector->getModel() ?? '') && null === $connector->getPendingModel()) {
            return new VramCheck(VramCheck::FITS);
        }
        $check = $this->fit->check($model);
        if (!$check->allows()) {
            return $check;
        }

        $connector->startDownload($model, $this->clock->now(), $by);
        $this->entityManager->flush();
        $this->bus->dispatch(new OllamaPullRequested((int) $connector->getId(), $model));

        return $check;
    }

    /**
     * The harness's default model from now on: the console's, and a new conversation's
     * first choice. One connector at most.
     *
     * @throws \InvalidArgumentException when the connector has no model yet
     */
    public function makeDefault(Connector $connector, string $by): void
    {
        if (null === $connector->getModel()) {
            throw new \InvalidArgumentException('A connector without a model cannot be the default.');
        }
        foreach ($this->connectors->findBy(['default' => true]) as $other) {
            $other->setDefault(false, $this->clock->now(), $by);
        }
        $connector->setDefault(true, $this->clock->now(), $by);
        $this->entityManager->flush();
    }

    /**
     * Gives a chat connector the name users see instead of its model's: trimmed, blank for
     * none (the technical name again), at most Connector::PSEUDONYM_LENGTH characters, and not another chat connector's
     * pseudonym (case ignored: the composer would offer two identical choices).
     *
     * @return self::PSEUDONYM_*|null why it was refused; null once saved
     *
     * @throws \InvalidArgumentException for a voice connector (never offered as a model)
     */
    public function rename(Connector $connector, string $pseudonym, string $by): ?string
    {
        if ($connector->getType()->isVoice()) {
            throw new \InvalidArgumentException('A voice connector has no pseudonym.');
        }
        $pseudonym = u($pseudonym)->trim();
        // In code points, as a VARCHAR counts them (length() counts graphemes: an emoji of several would pass).
        if (mb_strlen($pseudonym->toString()) > Connector::PSEUDONYM_LENGTH) {
            return self::PSEUDONYM_TOO_LONG;
        }
        if ($pseudonym->isEmpty()) {
            $connector->rename(null, $this->clock->now(), $by);
            $this->entityManager->flush();

            return null;
        }
        foreach ($this->connectors->ordered() as $other) {
            if ($other !== $connector && null !== $other->getPseudonym() && $pseudonym->ignoreCase()->equalsTo($other->getPseudonym())) {
                return self::PSEUDONYM_TAKEN;
            }
        }

        $connector->rename($pseudonym->toString(), $this->clock->now(), $by);
        $this->entityManager->flush();

        return null;
    }

    public function cancelDownload(Connector $connector, string $by): void
    {
        $connector->cancelDownload($this->clock->now(), $by);
        $this->entityManager->flush();
    }

    /**
     * Removes the connector. Its conversations stay: their owners pick another model at their next message. An Ollama
     * connector's model leaves Ollama's disk too, unless another connector uses it; a
     * download in progress is deleted by the worker once it ends.
     *
     * @throws \InvalidArgumentException for a voice connector (never deleted)
     */
    public function delete(Connector $connector): void
    {
        if (!$connector->isDeletable()) {
            throw new \InvalidArgumentException('A voice connector is turned off, never deleted.');
        }
        $model = ConnectorType::Ollama === $connector->getType() ? $connector->getModel() : null;
        // No account keeps a right to its key: PostgreSQL's identity never hands a key out again, but a restored dump
        // or a sequence reset could, and a child would then use a model never granted.
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            $user->forgetModel($connector->getKey());
        }
        $this->entityManager->remove($connector);
        $this->entityManager->flush();
        if (null !== $model) {
            $this->deleteUnusedModel($model);
        }
    }

    /**
     * Deletes an Ollama model from the disk when no connector uses it nor waits for it. False: kept (in use, or Ollama
     * refused), or put off.
     *
     * A turn keeps the model its connector had when it started (the connector is read once per message), so a turn
     * another worker runs may still call the model a connector just replaced: while any turn runs or waits on a local
     * model (or on a connector deleted meanwhile), the deletion is put off by a minute (OllamaModelDeletionRequested).
     */
    public function deleteUnusedModel(string $model): bool
    {
        if ($this->isUsed($model, $this->usedModels())) {
            return false;
        }
        if ($this->turnsOnLocalModels()) {
            $this->bus->dispatch(new OllamaModelDeletionRequested($model), [new DelayStamp(self::DELETION_DELAY_MS)]);

            return false;
        }

        return $this->ollama->delete($model);
    }

    /**
     * Whether a conversation has a turn running or queued on a connector that is not an OpenRouter one: an Ollama
     * connector, or one deleted since (its model may be the one to delete).
     */
    private function turnsOnLocalModels(): bool
    {
        return $this->turns->hasActiveOutside(array_map(static fn (Connector $connector): string => $connector->getKey(), $this->connectors->findBy(['type' => ConnectorType::OpenRouter])));
    }

    /**
     * Models on Ollama's disk that no connector uses nor waits for, with their size in bytes; empty when Ollama does
     * not answer.
     *
     * @return array<string, int>
     */
    public function unusedModels(): array
    {
        $used = $this->usedModels();
        $unused = [];
        foreach ($this->ollama->stored() ?? [] as $name => $model) {
            if (!$this->isUsed($name, $used)) {
                $unused[$name] = $model['size'];
            }
        }

        return $unused;
    }

    /**
     * How many conversations use the connector now (shown before deleting it).
     */
    public function conversationsOf(Connector $connector): int
    {
        return null === $connector->getId() ? 0 : $this->conversations->count(['connector' => $connector->getKey()]);
    }

    /**
     * Whether an eval series still to run uses this connector: deleting it would fail its remaining trials.
     */
    public function isEvaluated(Connector $connector): bool
    {
        return null !== $connector->getId() && array_any($this->evalSeries->open(), static fn (EvalSeries $series): bool => $series->getConnector() === $connector->getKey());
    }

    /**
     * @param list<string> $used usedModels()
     */
    private function isUsed(string $model, array $used): bool
    {
        return array_any($used, static fn (string $name): bool => OllamaModels::isSame($name, $model));
    }

    /**
     * @return list<string> the Ollama models connectors use or are downloading, and those of the eval series still to
     *                      run (a series keeps the model it was queued with, even once its connector changed)
     */
    private function usedModels(): array
    {
        $used = [];
        foreach ($this->connectors->findBy(['type' => ConnectorType::Ollama]) as $connector) {
            array_push($used, ...array_filter([$connector->getModel(), $connector->getPendingModel()]));
        }
        foreach ($this->evalSeries->open() as $series) {
            $used[] = $series->getModel();
        }

        return $used;
    }
}
