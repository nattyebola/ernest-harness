<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Eval\EvalFeature;
use App\Eval\EvalFileError;
use App\Eval\EvalLoader;
use App\Eval\EvalRunner;
use App\Eval\EvalScenario;
use App\Eval\SeriesDeleted;
use App\Eval\TrialRateLimited;
use App\Eval\Wilson;
use App\MessageHandler\EvalTrialHandler;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use App\SystemPrompt\SystemPrompts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\String\Slugger\AsciiSlugger;

use function Symfony\Component\String\u;

/**
 * Runs an eval file (Gherkin, docs/evals.md) N times per scenario through the real harness (TurnRunner)
 * and records every trial (eval_trial; its turns in turn_metrics, its cost in model_call; transcripts in
 * var/evals/<label>/). Every model goes through it, local or paid; a paid series costs money, and only the harness's
 * monthly dollar net applies from the console (SharingGuard). The series is an EvalSeries row too, without an account
 * (requested_by null: "console" on the admin page "Evals"), and stops before its next trial once cancelled there.
 */
#[AsCommand(name: 'eval:run', description: 'Runs an eval file (.feature) N times on a connector\'s model and records the verdicts')]
final readonly class EvalRunCommand
{
    // At least 10: one run proves nothing (docs/evals.md).
    private const int DEFAULT_RUNS = 10;

    public function __construct(
        private EvalLoader $loader,
        private EvalRunner $runner,
        private EvalTrialRepository $trials,
        private ModelCatalog $catalog,
        private ModelAvailability $availability,
        private ModelChoice $modelChoice,
        private ModelSelection $selection,
        private EvalSeriesRepository $series,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        #[Autowire(service: 'services_resetter')]
        private ServicesResetterInterface $servicesResetter,
        private SystemPrompts $systemPrompts,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Eval file (.feature), e.g. evals/bulletins.feature')] string $file,
        #[Option(description: 'Runs per scenario (default: the file\'s @runs:N tag, else 10)')] ?int $runs = null,
        #[Option(description: 'Connector to evaluate (its number in the admin section "Connectors"; default: the one made the default there, else the first OpenRouter one)', shortcut: 'c')] ?string $connector = null,
        #[Option(description: 'OpenRouter connector: another model to evaluate, any OpenRouter id (e.g. deepseek/deepseek-v4-pro)')] ?string $model = null,
        #[Option(description: 'OpenRouter connector: providers allowed to serve the model, comma-separated, no fallback')] ?string $provider = null,
        #[Option(description: 'Name of the series (letters, digits, ".", "_", "-"); default: file, model and time')] ?string $label = null,
        #[Option(description: 'Only the scenarios whose title contains this text')] ?string $scenario = null,
        #[Option(description: 'Without the additional instructions of the admin page "System prompt"')] bool $withoutAdditions = false,
    ): int {
        $connector ??= $this->catalog->defaultName() ?? '';
        if (!$this->catalog->has($connector) || !$this->availability->isEnabled($connector)) {
            $io->error(\sprintf('Connector "%s" is not in the catalog, is disabled or its service does not answer.', $connector));

            return Command::FAILURE;
        }
        if ((null !== $model || null !== $provider) && ConnectorType::OpenRouter !== $this->catalog->typeOf($connector)) {
            $io->error('--model and --provider apply to an OpenRouter connector only.');

            return Command::FAILURE;
        }
        // Same as agent:chat: the connector, and another model or providers for this run only (ModelChoice).
        $choice = [$connector, $model, null === $provider ? [] : array_values(array_filter(array_map(trim(...), explode(',', $provider)), static fn (string $name): bool => '' !== $name))];
        $this->modelChoice->choose(...$choice);
        try {
            return $this->series($io, $file, $runs, $connector, $label, $scenario, $choice, !$withoutAdditions);
        } finally {
            $this->modelChoice->reset();
        }
    }

    /**
     * @param array{0: string, 1: ?string, 2: list<string>} $choice
     */
    private function series(SymfonyStyle $io, string $file, ?int $runs, string $connector, ?string $label, ?string $scenario, array $choice, bool $additions): int
    {
        $path = Path::makeAbsolute($file, $this->projectDir);
        try {
            $feature = $this->loader->load($path);
        } catch (EvalFileError $e) {
            $io->error([$file, ...$e->errors]);

            return Command::FAILURE;
        }
        $scenarios = array_values(array_filter($feature->scenarios, static fn (EvalScenario $candidate): bool => null === $scenario || u($candidate->title)->ignoreCase()->containsAny($scenario)));
        if ([] === $scenarios) {
            $io->error('No scenario matches "'.$scenario.'".');

            return Command::FAILURE;
        }
        $model = $this->selection->model() ?? throw new \LogicException('A catalog connector has a model.');
        $label ??= new AsciiSlugger()->slug(pathinfo($file, \PATHINFO_FILENAME).'-'.$model.'-'.$this->clock->now()->format('Ymd-His'))->toString();
        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $label) || [] !== $this->trials->findBy(['label' => $label], limit: 1) || null !== $this->series->findOneBy(['label' => $label])) {
            $io->error(\sprintf('Label "%s": letters, digits, ".", "_" or "-" only, starting with a letter or a digit, and not a series that already exists.', $label));

            return Command::FAILURE;
        }
        $runs = max(1, $runs ?? $feature->runs ?? self::DEFAULT_RUNS);
        $relative = Path::isBasePath($this->projectDir, $path) ? Path::makeRelative($path, $this->projectDir) : $path;

        // Shown on the admin page "Evals" like a queued series; no account: the console.
        // Its system prompts frozen like a queued series': a change on the admin page does not reach the trials left.
        $series = new EvalSeries($label, [$relative], $connector, $model, $this->selection->providers(), $runs, \count($scenarios) * $runs, null, null, $this->clock->now(), $this->systemPrompts->freeze($connector), $additions ? $this->systemPrompts->freezeAdditions() : []);
        $series->start();
        $this->entityManager->persist($series);
        $this->entityManager->flush();
        $id = $series->getId() ?? throw new \LogicException('Series not saved.');
        $frozen = $this->systemPrompts->texts($series->getSystemPrompts());
        $frozenAdditions = $this->systemPrompts->texts($series->getAdditions());
        $this->modelChoice->freezeSystemPrompts($frozen, $frozenAdditions);

        $io->title(\sprintf('%s: %d scenario(s) × %d runs with connector %s (%s)', $feature->title, \count($scenarios), $runs, $connector, $model));
        $io->note($this->catalog->isLocal($connector) ? 'A long series keeps the GPU busy.' : 'A paid model: every trial costs money (the harness\'s monthly dollar net applies).');
        foreach ($scenarios as $candidate) {
            for ($number = 1; $number <= $runs; ++$number) {
                // Read again before each trial: the reset below detaches it, and the admin may have cancelled it.
                $series = $this->series->find($id);
                if (!$series instanceof EvalSeries || $series->isClosed()) {
                    $io->warning('Series cancelled from the admin page "Evals": no more trials.');
                    break 2;
                }
                try {
                    $trial = $this->trial($io, $feature->withFile($relative), $candidate, $number, $connector, $label);
                } catch (SeriesDeleted) {
                    $io->warning('Series deleted from the admin page "Evals": nothing of this trial was kept.');
                    break 2;
                }
                if (!$trial instanceof EvalTrial) {
                    $this->series->close($id, EvalSeries::RATE_LIMITED, $this->clock->now());
                    $io->error('The provider\'s rate limit stopped the series: the remaining trials were not run.');
                    break 2;
                }
                $this->series->countTrialDone($id);
                $details = array_filter(array_map(static fn (array $check): string => $check['detail'], $trial->getChecks()));
                $io->writeln(\sprintf(
                    '%s #%d: <%s>%s</> %.1f s%s%s',
                    $candidate->title,
                    $number,
                    'ok' === $trial->getVerdict() ? 'info' : 'comment',
                    strtoupper($trial->getVerdict()),
                    $trial->getDurationMs() / 1000,
                    [] === $details ? '' : ' · '.implode(' · ', $details),
                    null === $trial->getError() ? '' : ' · '.$trial->getError(),
                ));
                // Like the Messenger worker after each message: each trial starts from fresh services. In debug, the
                // Traceable decorators of symfony/ai and Doctrine's query log keep every call, and a long series hits
                // the CLI's 128 MB. The reset clears ModelChoice too: chosen again.
                $this->servicesResetter->reset();
                $this->modelChoice->choose(...$choice);
                $this->modelChoice->freezeSystemPrompts($frozen, $frozenAdditions);
            }
        }
        // No-op when already closed (cancelled from the page, stopped by the rate limit).
        $this->series->close($id, EvalSeries::DONE, $this->clock->now());
        $series = $this->series->find($id);
        if ($series instanceof EvalSeries) {
            $this->entityManager->refresh($series);
        }

        $this->summary($io, $label);
        $io->text(\sprintf('Series "%s"; transcripts in var/evals/%s/; compare with: bin/console eval:compare <label> %s', $label, $label, $label));

        // Incomplete for a reason outside the model: a script must not take it for a finished series.
        return EvalSeries::RATE_LIMITED === $series?->getStatus() ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * One trial; one stopped by the provider's rate limit is run again a minute later, as many times as the worker
     * would (EvalTrialHandler). Null: still refused after that.
     */
    private function trial(SymfonyStyle $io, EvalFeature $feature, EvalScenario $scenario, int $number, string $connector, string $label): ?EvalTrial
    {
        for ($attempt = 0;; ++$attempt) {
            try {
                return $this->runner->run($feature, $scenario, $number, $connector, $label);
            } catch (TrialRateLimited $e) {
                if ($attempt >= EvalTrialHandler::MAX_REQUEUES) {
                    return null;
                }
                $io->warning(\sprintf('%s #%d: rate limit of the provider, run again in %d s. %s', $scenario->title, $number, intdiv(EvalTrialHandler::REQUEUE_DELAY_MS, 1000), $e->getMessage()));
                $this->clock->sleep(EvalTrialHandler::REQUEUE_DELAY_MS / 1000);
            }
        }
    }

    private function summary(SymfonyStyle $io, string $label): void
    {
        $rows = [];
        foreach ($this->trials->summary($label) as $row) {
            [$low, $high] = Wilson::interval($row['ok'], $row['trials']);
            $rows[] = [$row['scenario'], \sprintf('%d/%d', $row['ok'], $row['trials']), \sprintf('%.0f–%.0f %%', $low, $high), $row['extra'], \sprintf('%.1f', $row['seconds']), \sprintf('%.1f', $row['toolCalls']), \sprintf('%.0f', $row['completionTokens']), null === $row['cost'] ? '—' : \sprintf('%.4f', $row['cost'])];
        }
        $io->table(['Scenario', 'OK', '95 % CI', 'Extra', 's / trial', 'Tool calls', 'Output tokens', '$ / trial'], $rows);
    }
}
