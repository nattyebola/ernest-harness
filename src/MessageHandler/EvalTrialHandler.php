<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\EvalSeries;
use App\Eval\EvalCatalog;
use App\Eval\EvalRunner;
use App\Eval\SeriesDeleted;
use App\Eval\TrialRateLimited;
use App\Message\EvalTrialRequested;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use App\SystemPrompt\SystemPrompts;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * One trial of a queued series, in the worker after the chat's turns: skipped when the series is closed (cancelled,
 * cost cap reached), run with the series' model and providers otherwise, then counted.
 *
 * A trial stopped by the provider's rate limit is not counted: put back in the queue a minute later, at most
 * MAX_REQUEUES times, then the series stops (EvalSeries::RATE_LIMITED) rather than record trials that measure nothing.
 */
#[AsMessageHandler]
final readonly class EvalTrialHandler
{
    public const int MAX_REQUEUES = 3;
    public const int REQUEUE_DELAY_MS = 60_000;

    public function __construct(
        private EvalSeriesRepository $series,
        private EvalTrialRepository $trials,
        private EvalCatalog $catalog,
        private EvalRunner $runner,
        private ModelCatalog $models,
        private ModelAvailability $availability,
        private ModelChoice $modelChoice,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
        private SystemPrompts $systemPrompts,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(EvalTrialRequested $trial): void
    {
        $series = $this->series->find($trial->seriesId);
        if (!$series instanceof EvalSeries || $series->isClosed()) {
            return;
        }
        // Its connector was deleted or turned off since it was queued: no model left to evaluate, and a local model
        // turned off must not be loaded onto the GPU again.
        if (!$this->models->has($series->getConnector()) || !$this->availability->isEnabled($series->getConnector())) {
            $this->logger->info(\sprintf('Eval series %s cancelled: its connector no longer exists or was turned off.', $series->getLabel()));
            $this->series->close($trial->seriesId, EvalSeries::CANCELLED, $this->clock->now());

            return;
        }
        $cap = $series->getMaxCost();
        if (null !== $cap && $this->trials->costOf($series->getLabel()) >= $cap) {
            $this->logger->info(\sprintf('Eval series %s stopped: cost cap of %.2f $ reached.', $series->getLabel(), $cap));
            $this->series->close($trial->seriesId, EvalSeries::COST_CAP, $this->clock->now());

            return;
        }
        $this->series->markRunning($trial->seriesId);

        $feature = $this->catalog->get($trial->file);
        $scenario = null;
        foreach ($feature->scenarios ?? [] as $candidate) {
            if ($candidate->title === $trial->scenario) {
                $scenario = $candidate;
            }
        }
        if ($feature instanceof \App\Eval\EvalFeature && null !== $scenario) {
            // The model and providers resolved when the series was queued: the connector may have changed since.
            $this->modelChoice->choose($series->getConnector(), $series->getModel(), $series->getProviders());
            // Same for the system prompts frozen with it.
            $this->modelChoice->freezeSystemPrompts($this->systemPrompts->texts($series->getSystemPrompts()), $this->systemPrompts->texts($series->getAdditions()));
            try {
                $this->runner->run($feature, $scenario, $trial->number, $series->getConnector(), $series->getLabel());
            } catch (TrialRateLimited $e) {
                $this->rateLimited($trial, $series, $e);

                return;
            } catch (SeriesDeleted) {
                // Cancelled, then deleted from the admin page: nothing of this trial was kept, nothing left to count.
                $this->logger->info(\sprintf('Eval trial "%s" #%d dropped: series %s deleted.', $trial->scenario, $trial->number, $series->getLabel()));

                return;
            } catch (\Throwable $e) {
                // EvalRunner records any failure of the scenario as a wrong trial: what escapes it is the harness's own
                // (the database, the transcript). Counted all the same, or the series would wait for it for ever.
                $this->logger->error(\sprintf('Eval trial "%s" #%d of %s not recorded: %s', $trial->scenario, $trial->number, $series->getLabel(), $e->getMessage()), ['exception' => $e]);
            } finally {
                $this->modelChoice->reset();
            }
        } else {
            // The file changed since the series was queued: the trial cannot run, the series still ends.
            $this->logger->warning(\sprintf('Eval trial skipped: "%s" no longer in %s.', $trial->scenario, $trial->file));
        }

        $this->series->countTrialDone($trial->seriesId);
        // Cancelled, then deleted from the admin while a trial that could not run was skipped: nothing left to close.
        if (0 === $this->series->count(['id' => $trial->seriesId])) {
            return;
        }
        $this->entityManager->refresh($series);
        if ($series->getTrialsDone() >= $series->getTrialsTotal()) {
            $this->series->close($trial->seriesId, EvalSeries::DONE, $this->clock->now());
        }
    }

    private function rateLimited(EvalTrialRequested $trial, EvalSeries $series, TrialRateLimited $e): void
    {
        if ($trial->requeues >= self::MAX_REQUEUES) {
            $this->logger->error(\sprintf('Eval series %s stopped: rate limit of the provider, %d times on "%s" #%d.', $series->getLabel(), $trial->requeues + 1, $trial->scenario, $trial->number), ['error' => $e->getMessage()]);
            $this->series->close($trial->seriesId, EvalSeries::RATE_LIMITED, $this->clock->now());

            return;
        }
        $this->logger->warning(\sprintf('Eval trial "%s" #%d of %s hit the rate limit: queued again in %d s.', $trial->scenario, $trial->number, $series->getLabel(), intdiv(self::REQUEUE_DELAY_MS, 1000)), ['error' => $e->getMessage()]);
        $this->bus->dispatch(new EvalTrialRequested($trial->seriesId, $trial->file, $trial->scenario, $trial->number, $trial->requeues + 1), [new DelayStamp(self::REQUEUE_DELAY_MS)]);
    }
}
