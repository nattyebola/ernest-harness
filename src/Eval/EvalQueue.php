<?php

declare(strict_types=1);

namespace App\Eval;

use App\Entity\EvalSeries;
use App\Entity\User;
use App\Message\EvalTrialRequested;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\EvalSeriesRepository;
use App\SystemPrompt\SystemPrompts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\String\ByteString;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Queues an eval series from the admin: one EvalSeries row, then one EvalTrialRequested message per trial, run by the
 * worker after the chat's turns (transport "background"). Run numbers come first, so that every scenario gets results early.
 */
final readonly class EvalQueue
{
    public const int MAX_RUNS = 50;

    public function __construct(
        private EvalCatalog $catalog,
        private ModelCatalog $models,
        private ModelAvailability $availability,
        private ModelChoice $modelChoice,
        private ModelSelection $selection,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private SystemPrompts $systemPrompts,
        private EvalSeriesRepository $series,
    ) {
    }

    /**
     * @param list<string> $files     eval files of the catalogue ("evals/bulletins.feature")
     * @param string       $connector the connector's key (ModelCatalog name)
     * @param string|null  $model     another OpenRouter model (OpenRouter connector only; null: the connector's own)
     * @param list<string> $providers OpenRouter providers (OpenRouter connector only)
     * @param bool         $additions with the admins' additional instructions; without, the series measures the model
     *                                with Ernest's prompt alone and compares with other installations'
     *
     * @throws \InvalidArgumentException a file, connector, number of runs or cap the queue refuses
     */
    public function enqueue(array $files, string $connector, ?string $model, array $providers, int $runs, ?float $maxCost, ?User $requestedBy, bool $additions = false): EvalSeries
    {
        if (!$this->models->has($connector) || !$this->availability->isEnabled($connector)) {
            throw new \InvalidArgumentException(\sprintf('Connector "%s" is not in the catalog, is disabled or its service does not answer.', $connector));
        }
        if ($runs < 1 || $runs > self::MAX_RUNS || (null !== $maxCost && $maxCost <= 0)) {
            throw new \InvalidArgumentException('Runs from 1 to '.self::MAX_RUNS.', and a positive cost cap.');
        }
        $catalog = $this->catalog->all();
        $features = [];
        foreach (array_values(array_unique($files)) as $file) {
            $features[] = $catalog[$file] ?? throw new \InvalidArgumentException(\sprintf('"%s" is not an eval file of the project.', $file));
        }
        if ([] === $features) {
            throw new \InvalidArgumentException('No eval file.');
        }
        $openRouter = ConnectorType::OpenRouter === $this->models->typeOf($connector);
        $model = $openRouter ? $model : null;
        $providers = $openRouter ? $providers : [];

        // The model and providers the trials will use, resolved now (the admin may change the connector before they
        // run): without a model, the connector's own, with its pinned providers.
        $this->modelChoice->choose($connector, $model, $providers);
        try {
            $resolved = $this->selection->model() ?? throw new \LogicException('A catalog connector has a model.');
            $providers = $this->selection->providers();
        } finally {
            $this->modelChoice->reset();
        }

        $now = $this->clock->now();
        $label = new AsciiSlugger()->slug(\sprintf('%s-%s-%s', $resolved, $now->format('Ymd-His'), ByteString::fromRandom(4, '0123456789abcdef')->toString()))->lower()->toString();
        $total = array_sum(array_map(static fn (EvalFeature $feature): int => \count($feature->scenarios), $features)) * $runs;
        // The system prompts too: the trials run later, the admin may change them meanwhile.
        $series = new EvalSeries($label, array_map(static fn (EvalFeature $feature): string => $feature->file, $features), $connector, $resolved, $providers, $runs, $total, $maxCost, $requestedBy?->getId(), $now, $this->systemPrompts->freeze($connector), $additions ? $this->systemPrompts->freezeAdditions() : []);
        $this->entityManager->persist($series);
        $this->entityManager->flush();

        $id = $series->getId() ?? throw new \LogicException('Series not saved.');
        for ($number = 1; $number <= $runs; ++$number) {
            foreach ($features as $feature) {
                foreach ($feature->scenarios as $scenario) {
                    $this->bus->dispatch(new EvalTrialRequested($id, $feature->file, $scenario->title, $number));
                }
            }
        }

        return $series;
    }

    /**
     * The trials still queued will be skipped; the one running finishes. A series that ended meanwhile keeps its end
     * (done, cost cap…): the entity is refreshed with what the database holds.
     */
    public function cancel(EvalSeries $series): void
    {
        $this->series->close($series->getId() ?? throw new \LogicException('Series not saved.'), EvalSeries::CANCELLED, $this->clock->now());
        $this->entityManager->refresh($series);
    }
}
