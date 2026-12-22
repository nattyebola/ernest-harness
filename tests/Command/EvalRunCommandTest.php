<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Entity\ModelCall;
use App\Entity\SystemPromptSetting;
use App\Model\ModelChoice;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use App\Repository\TurnMetricsRepository;
use App\Tests\Isolation\TestFiles;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\UuidV7;

/**
 * eval:run as its users run it: a .feature file, N trials through the real harness (the local agent, answered by
 * MockOllama; commands by the mocked sandbox), verdicts recorded, test data cleaned up.
 */
final class EvalRunCommandTest extends KernelTestCase
{
    use UsesConnectors;

    private const string LABEL = 'test-series';

    private string $file;
    private string $relative;
    private string $local;
    private string $paid;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->local = self::ollama();
        $this->paid = self::openRouter();
        // Inside the project (eval:run stores a path relative to it), one file per test: paratest runs in parallel.
        $this->relative = 'var/test/count-'.basename(TestFiles::directory()).'.feature';
        $this->file = self::getContainer()->getParameter('kernel.project_dir').'/'.$this->relative;
        new Filesystem()->dumpFile($this->file, <<<'GHERKIN'
            # language: fr
            Fonctionnalité: Compter des lignes
              Scénario: Trois lignes
                Étant donné le fichier "notes.txt" contenant :
                  """
                  un
                  deux
                  trois
                  """
                Quand je demande "Combien de lignes dans scratch/notes.txt ?"
                Alors la réponse donne le nombre 3
                Et l'agent a lancé une commande contenant "wc -l"
                Et la réponse ne contient pas "quatre"

            GHERKIN);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->file);
        MockOllama::reset();
        parent::tearDown();
    }

    public function testRunsEachTrialThroughTheHarnessAndRecordsItsVerdict(): void
    {
        $answer = static fn (string $content): string => json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => $content], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 100, 'eval_count' => 20], \JSON_THROW_ON_ERROR);
        $bash = json_encode(['exit_code' => 0, 'stdout' => "3 scratch/notes.txt\n", 'stderr' => '', 'truncated' => false, 'timed_out' => false], \JSON_THROW_ON_ERROR);
        // Trial 1 counts with wc; trial 2 answers without running anything (wrong: no command).
        MockOllama::$chat = [$answer("Je compte.\n```shell\nwc -l scratch/notes.txt\n```"), $answer('Il y a 3 lignes.'), $answer('Il y a 3 lignes.')];
        MockOllama::$bash = [$bash];

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));
        $tester->execute(['file' => $this->relative, '--runs' => 2, '--label' => self::LABEL, '--connector' => $this->local]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Trois lignes #1: OK', $display);
        self::assertStringContainsString('Trois lignes #2: WRONG', $display);
        self::assertMatchesRegularExpression('/Trois lignes\s+1\/2\s+9.?.?91 %/u', $display, 'Rate and 95 % interval per scenario.');

        $trials = self::getContainer()->get(EvalTrialRepository::class)->findBy(['label' => self::LABEL], ['number' => 'ASC']);
        self::assertSame(['ok', 'wrong'], array_map(static fn (EvalTrial $trial): string => $trial->getVerdict(), $trials));
        self::assertSame(['ok', 'wrong', 'ok'], array_column($trials[1]->getChecks(), 'verdict'), 'Each check is kept: the second trial ran no command.');
        self::assertSame($this->relative, $trials[0]->getFile());
        self::assertSame('qwen3:14b', $trials[0]->getModel());

        $series = self::getContainer()->get(EvalSeriesRepository::class)->findOneBy(['label' => self::LABEL]);
        self::assertInstanceOf(EvalSeries::class, $series, 'The series is listed on the admin page "Evals".');
        self::assertSame([[$this->relative], $this->local, 'qwen3:14b', 2, 2, 2, null, EvalSeries::DONE], [$series->getFiles(), $series->getConnector(), $series->getModel(), $series->getRuns(), $series->getTrialsTotal(), $series->getTrialsDone(), $series->getRequestedBy(), $series->getStatus()]);
        self::assertNotNull($series->getFinishedAt());

        $metrics = self::getContainer()->get(TurnMetricsRepository::class)->findBy(['conversationId' => $trials[0]->getConversationId()]);
        self::assertCount(1, $metrics, 'The trial\'s turn is in turn_metrics.');
        self::assertSame([2, 1], [$metrics[0]->getModelCalls(), $metrics[0]->getToolCalls()]);

        $workspace = self::getContainer()->get(Workspace::class);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        foreach ($trials as $trial) {
            self::assertDirectoryDoesNotExist($workspace->conversationDirectoryOf(null, $trial->getConversationId()), 'Work directory deleted.');
            $id = $trial->getConversationId();
            self::assertInstanceOf(UuidV7::class, $id);
            self::assertCount(0, $store->load($id), 'History deleted.');
        }
        $stops = array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/session/stop'));
        self::assertCount(2, $stops, 'Each trial stops its shell in the sandbox.');
        $transcript = self::getContainer()->getParameter('app.evals_dir').'/'.self::LABEL.'/trois-lignes-1.txt';
        self::assertFileExists($transcript);
        self::assertStringContainsString('→ run_command({"command":"wc -l scratch/notes.txt"', new Filesystem()->readFile($transcript));
        self::assertSame([], self::getContainer()->get('ai.traceable_agent.ollama')->getCalls(), 'Services are reset after each trial, like the worker does: nothing piles up over a long series.');
    }

    /**
     * The admins' additional instructions reach the model unless --without-additions leaves them out.
     */
    public function testTheAdditionalInstructionsCanBeLeftOut(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $setting = new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.test');
        $setting->add(['fr' => 'Demande la classe.'], new \DateTimeImmutable(), 'admin@example.test');
        $entityManager->persist($setting);
        $entityManager->flush();
        /** @param array<string, bool> $options */
        $sent = function (string $label, array $options): string {
            $before = \count(MockOllama::$requests);
            MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => 'Il y a 3 lignes.'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 100, 'eval_count' => 20], \JSON_THROW_ON_ERROR)];
            new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'))->execute(['file' => $this->relative, '--runs' => 1, '--label' => $label, '--connector' => $this->local, ...$options]);

            $chats = array_filter(\array_slice(MockOllama::$requests, $before), static fn (array $request): bool => str_ends_with($request['url'], '/api/chat'));

            return implode("\n", array_map(static fn (array $request): string => $request['body'], $chats));
        };

        self::assertStringContainsString('Demande la classe.', $sent('with-additions', []));
        $without = $sent('without-additions', ['--without-additions' => true]);
        self::assertNotSame('', $without);
        self::assertStringNotContainsString('Demande la classe.', $without);
    }

    /**
     * Every model goes through the evals, paid ones too: the model chosen for the run is the one recorded, and the series reports its exact cost (model_call, linked by the trial's conversation).
     */
    public function testAPaidModelIsEvaluatedWithItsCost(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('Il y a 3 lignes.', 0.0004), MockOllama::openRouterStream('Il y a 3 lignes.', 0.0004)];

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));
        $tester->execute(['file' => $this->relative, '--runs' => 2, '--label' => self::LABEL, '--connector' => $this->paid, '--model' => 'example/small-coder']);

        $tester->assertCommandIsSuccessful();
        $trials = $container->get(EvalTrialRepository::class)->findBy(['label' => self::LABEL], ['number' => 'ASC']);
        self::assertCount(2, $trials);
        self::assertSame(['example/small-coder', 'example/small-coder'], array_map(static fn (EvalTrial $trial): string => $trial->getModel(), $trials), 'The model chosen for the run, kept after the services are reset between trials.');
        $requests = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')));
        self::assertCount(2, $requests);
        foreach ($requests as $request) {
            self::assertStringContainsString('"model":"example\/small-coder"', $request['body']);
        }
        $calls = $entityManager->getRepository(ModelCall::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $calls);
        self::assertEquals($trials[0]->getConversationId(), $calls[0]->getConversationId(), 'The cost is linked to the trial.');
        self::assertNull($calls[0]->getUserId());
        self::assertMatchesRegularExpression('/0\.0004\s*$/m', $tester->getDisplay(), 'Cost per trial in the summary.');
        self::assertNull($container->get(ModelChoice::class)->model(), 'The model choice ends with the run.');
        self::assertNull($container->get(ModelChoice::class)->connector());
    }

    /**
     * The provider's rate limit says nothing about the model (a burst of 429s can mark dozens of trials "wrong" in minutes):
     * a refused trial is run again a minute later, and after that the series stops, with no trial recorded.
     */
    public function testTheRateLimitStopsTheSeriesWithoutRecordingAWrongTrial(): void
    {
        $container = self::getContainer();
        $container->set('clock', $clock = new MockClock('2026-12-01 22:13:44'));
        // Every call refused: 4 sends per trial (OpenRouterRateLimitedClient), 4 attempts of the trial.
        MockOllama::$openRouterChat = array_map(static fn (): MockResponse => new MockResponse('{"error":{"code":429,"message":"Rate limit exceeded: new-account-rpm/example/small-coder. Rate limit reached: new accounts are limited to 20 requests per minute for this model."}}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '5']]), range(1, 16));

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));
        $tester->execute(['file' => $this->relative, '--runs' => 2, '--label' => self::LABEL, '--connector' => $this->paid, '--model' => 'example/small-coder']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(0, $container->get(EvalTrialRepository::class)->count(['label' => self::LABEL]), 'No trial recorded as wrong.');
        $series = $container->get(EvalSeriesRepository::class)->findOneBy(['label' => self::LABEL]);
        self::assertSame([EvalSeries::RATE_LIMITED, 0], [$series?->getStatus(), $series?->getTrialsDone()]);
        self::assertSame([], MockOllama::$openRouterChat, 'Run 4 times, never the second trial.');
        self::assertStringContainsString('rate limit', $tester->getDisplay());
        self::assertGreaterThanOrEqual(3 * 60, $clock->now()->getTimestamp() - new \DateTimeImmutable('2026-12-01 22:13:44')->getTimestamp(), 'A minute between two attempts (mocked clock).');
    }

    /**
     * Cancelled from the admin page while a trial runs: that trial ends, no other starts.
     */
    public function testASeriesCancelledFromTheAdminStopsBeforeItsNextTrial(): void
    {
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $answer = json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => '3'], 'done' => true], \JSON_THROW_ON_ERROR);
        // The model's answer to trial 1 arrives after the admin cancelled the series.
        MockOllama::$chat = [(static function () use ($connection, $answer): \Generator {
            $connection->executeStatement("UPDATE eval_series SET status = 'cancelled'");
            yield $answer;
        })(), $answer, $answer];

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));
        $tester->execute(['file' => $this->relative, '--runs' => 3, '--label' => self::LABEL, '--connector' => $this->local]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Series cancelled', $tester->getDisplay());
        self::assertCount(1, self::getContainer()->get(EvalTrialRepository::class)->findBy(['label' => self::LABEL]));
        $series = self::getContainer()->get(EvalSeriesRepository::class)->findOneBy(['label' => self::LABEL]);
        self::assertSame([EvalSeries::CANCELLED, 1, 3], [$series?->getStatus(), $series?->getTrialsDone(), $series?->getTrialsTotal()]);
    }

    public function testAnExistingSeriesIsNotMixedWithANewOne(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => '3'], 'done' => true], \JSON_THROW_ON_ERROR)];
        $application = new Application(self::$kernel ?? self::bootKernel());
        new CommandTester($application->find('eval:run'))->execute(['file' => $this->relative, '--runs' => 1, '--label' => self::LABEL, '--connector' => $this->local]);

        $again = new CommandTester($application->find('eval:run'));

        self::assertSame(Command::FAILURE, $again->execute(['file' => $this->relative, '--runs' => 1, '--label' => self::LABEL, '--connector' => $this->local]));
        self::assertStringContainsString('already exists', $again->getDisplay());
    }

    /**
     * A long series must fit in the CLI's 128 MB: once the first trials have loaded their classes, a trial leaves
     * nothing behind (a few hundred bytes per trial here, 0 in dev against a fake Ollama; several hundred kB per trial
     * without the services' reset).
     */
    public function testATrialLeavesNoMemoryBehind(): void
    {
        $answers = static function (int $trials): void {
            // A generator runs when its answer is read: it empties the requests MockOllama keeps, the test's own pile.
            $answer = static function (string $content): \Generator {
                MockOllama::$requests = [];
                yield json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => $content], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 100, 'eval_count' => 20], \JSON_THROW_ON_ERROR);
            };
            for ($trial = 0; $trial < $trials; ++$trial) {
                MockOllama::$chat[] = $answer("Je compte.\n```shell\nwc -l scratch/notes.txt\n```");
                MockOllama::$chat[] = $answer('Il y a 3 lignes.');
                MockOllama::$bash[] = json_encode(['exit_code' => 0, 'stdout' => "3 scratch/notes.txt\n", 'stderr' => '', 'truncated' => false, 'timed_out' => false], \JSON_THROW_ON_ERROR);
            }
        };
        $application = new Application(self::$kernel ?? self::bootKernel());
        // Warm-up: the first trials load the harness's classes (no OPcache in the CLI) and fill its caches.
        $answers(3);
        new CommandTester($application->find('eval:run'))->execute(['file' => $this->relative, '--runs' => 3, '--label' => self::LABEL.'-warm-up', '--connector' => $this->local]);
        gc_collect_cycles();
        $before = memory_get_usage();

        $answers(20);
        $tester = new CommandTester($application->find('eval:run'));
        $tester->execute(['file' => $this->relative, '--runs' => 20, '--label' => self::LABEL, '--connector' => $this->local]);
        gc_collect_cycles();

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Trois lignes #20: OK', $tester->getDisplay());
        self::assertLessThan(20 * 8 * 1024, memory_get_usage() - $before, 'Less than 8 kB per trial.');
    }

    public function testAnotherModelIsRefusedOnALocalConnector(): void
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));

        self::assertSame(Command::FAILURE, $tester->execute(['file' => $this->relative, '--label' => self::LABEL, '--connector' => $this->local, '--model' => 'example/small-coder']));
        self::assertStringContainsString('OpenRouter connector only', $tester->getDisplay());
        self::assertNull(self::getContainer()->get(EvalSeriesRepository::class)->findOneBy(['label' => self::LABEL]));
    }

    public function testAConnectorWithoutAModelIsRefused(): void
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('eval:run'));

        self::assertSame(Command::FAILURE, $tester->execute(['file' => $this->relative, '--label' => self::LABEL, '--connector' => '999999']));
        self::assertStringContainsString('not in the catalog', $tester->getDisplay());
    }
}
