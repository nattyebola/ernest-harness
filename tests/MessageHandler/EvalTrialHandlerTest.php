<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\EvalAbandonedTrial;
use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Entity\ModelCall;
use App\Entity\SystemPrompt;
use App\Entity\SystemPromptSetting;
use App\Entity\TurnMetrics;
use App\Eval\EvalDeletion;
use App\Eval\EvalQueue;
use App\Eval\Transcripts;
use App\Message\EvalTrialRequested;
use App\MessageHandler\EvalTrialHandler;
use App\Model\ModelAvailability;
use App\Model\ModelChoice;
use App\OpenRouter\OpenRouterRateLimitedClient;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use App\SystemPrompt\SystemPrompts;
use App\Tests\Eval\ClosesSeries;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * A trial of a series queued from the admin, as the worker handles it: run with the series' agent, counted, the series
 * closed at its last trial, cancelled or over its cost cap.
 */
final class EvalTrialHandlerTest extends KernelTestCase
{
    use ClosesSeries;
    use UsesConnectors;

    private const string FILE = 'evals/sobriete.feature';
    private const string SCENARIO = 'La date est déjà dans le contexte';

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    public function testATrialRunsAndTheLastOneClosesTheSeries(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => 'Nous sommes le mardi 1er décembre 2026.'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 10], \JSON_THROW_ON_ERROR)];
        $series = $this->series(total: 1);

        $this->handle($series);

        $trials = $this->entityManager()->getRepository(EvalTrial::class)->findBy(['label' => 'series-test']);
        self::assertCount(1, $trials);
        self::assertSame(['ok', self::SCENARIO, 'qwen3:14b'], [$trials[0]->getVerdict(), $trials[0]->getScenario(), $trials[0]->getModel()]);
        $this->entityManager()->refresh($series);
        self::assertSame([1, EvalSeries::DONE], [$series->getTrialsDone(), $series->getStatus()]);
        self::assertNotNull($series->getFinishedAt());
    }

    public function testACancelledSeriesSkipsItsRemainingTrials(): void
    {
        $series = $this->series(total: 2);
        self::closeSeries(EvalSeries::CANCELLED, $series);

        $this->handle($series);

        self::assertSame(0, $this->entityManager()->getRepository(EvalTrial::class)->count(['label' => 'series-test']));
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')), 'No model call.');
    }

    public function testASeriesStopsAtItsCostCap(): void
    {
        $series = $this->series(total: 3, maxCost: 0.01);
        // A first trial already spent the cap.
        $conversation = Uuid::v7();
        $this->entityManager()->persist(new EvalTrial('series-test', self::FILE, self::SCENARIO, 1, $series->getConnector(), 'qwen/qwen4-max', $conversation, 'ok', [], new \DateTimeImmutable(), 1000));
        $this->entityManager()->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.012, conversationId: $conversation));
        $this->entityManager()->flush();

        $this->handle($series, number: 2);

        $this->entityManager()->refresh($series);
        self::assertSame(EvalSeries::COST_CAP, $series->getStatus());
        self::assertSame(1, $this->entityManager()->getRepository(EvalTrial::class)->count(['label' => 'series-test']), 'The second trial did not run.');
    }

    /**
     * The connector was deleted after the series was queued: nothing left to evaluate, the series ends.
     */
    public function testASeriesWhoseConnectorWasDeletedIsCancelled(): void
    {
        $series = $this->series(total: 2, connector: '999999');

        $this->handle($series);

        $this->entityManager()->refresh($series);
        self::assertSame(EvalSeries::CANCELLED, $series->getStatus());
        self::assertSame(0, $this->entityManager()->getRepository(EvalTrial::class)->count(['label' => 'series-test']));
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')), 'No model call.');
    }

    /** Turned off by the admin while the series waits: a local model would be loaded onto the GPU again. */
    public function testASeriesWhoseConnectorWasTurnedOffIsCancelled(): void
    {
        $connector = self::ollama();
        self::getContainer()->get(ModelAvailability::class)->setEnabled($connector, false, 'admin@example.test');
        $series = $this->series(total: 2, connector: $connector);

        $this->handle($series);

        $this->entityManager()->refresh($series);
        self::assertSame(EvalSeries::CANCELLED, $series->getStatus());
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')), 'No model call.');
    }

    /**
     * The model resolved when the series was queued is the one evaluated, even if the connector changed since.
     */
    public function testATrialKeepsTheModelOfItsSeries(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'gemma4:12b', 'message' => ['role' => 'assistant', 'content' => 'Nous sommes le mardi 1er décembre 2026.'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 10], \JSON_THROW_ON_ERROR)];
        $series = $this->series(total: 1, connector: self::ollama('qwen3:14b'), model: 'gemma4:12b');

        $this->handle($series);

        $trials = $this->entityManager()->getRepository(EvalTrial::class)->findBy(['label' => 'series-test']);
        self::assertSame(['gemma4:12b', $series->getConnector()], [$trials[0]->getModel(), $trials[0]->getConnector()]);
        $chat = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')));
        self::assertStringContainsString('"model":"gemma4:12b"', $chat[0]['body']);
    }

    /**
     * The system prompt frozen when the series was queued is the one evaluated, even if the admin changed it since: a
     * series never mixes two prompts.
     */
    public function testATrialKeepsTheSystemPromptOfItsSeries(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => 'Nous sommes le mardi 1er décembre 2026.'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 10], \JSON_THROW_ON_ERROR)];
        $connector = self::ollama();
        $prompts = self::getContainer()->get(SystemPrompts::class);
        $setting = new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.test');
        $setting->change(true, ['fr' => 'Prompt du lancement.'], new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();
        $series = $this->series(total: 1, connector: $connector, systemPrompts: $prompts->freeze($connector));
        // Changed after the series was queued.
        $setting->change(true, ['fr' => 'Prompt changé depuis.'], new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->flush();

        $this->handle($series);

        $chat = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')));
        /** @var array{messages: list<array{role: string, content: string}>} $body */
        $body = json_decode($chat[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['system', 'Prompt du lancement.'], [$body['messages'][0]['role'], $body['messages'][0]['content']]);
        $trial = $this->entityManager()->getRepository(EvalTrial::class)->findOneBy(['label' => 'series-test']);
        $metrics = $this->entityManager()->getRepository(TurnMetrics::class)->findOneBy(['conversationId' => $trial?->getConversationId()]);
        self::assertSame(SystemPrompt::hashOf('Prompt du lancement.'), $metrics?->getSystemPrompt());
        self::assertSame(SystemPrompt::hashOf('Prompt du lancement.'), $series->getSystemPrompts()['fr']);
        self::assertNull(self::getContainer()->get(ModelChoice::class)->systemPrompts(), 'Released after the trial.');
    }

    /**
     * evals/consignes.feature brings its own instructions: they follow the series' prompt, instead of the admins'.
     */
    public function testAScenarioBringsItsOwnAdditionalInstructions(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => '84'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 10], \JSON_THROW_ON_ERROR)];
        $connector = self::ollama();
        $prompts = self::getContainer()->get(SystemPrompts::class);
        $setting = new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.test');
        $setting->change(true, ['fr' => 'Prompt global.'], new \DateTimeImmutable(), 'admin@example.test');
        $setting->add(['fr' => 'Consigne de cette installation.'], new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();
        $series = new EvalSeries('series-test', ['evals/consignes.feature'], $connector, 'qwen3:14b', [], 1, 1, null, null, new \DateTimeImmutable(), $prompts->freeze($connector), $prompts->freezeAdditions());
        $this->entityManager()->persist($series);
        $this->entityManager()->flush();

        self::getContainer()->get(EvalTrialHandler::class)(new EvalTrialRequested((int) $series->getId(), 'evals/consignes.feature', 'Une question simple, sans demander la classe', 1));

        $trial = $this->entityManager()->getRepository(EvalTrial::class)->findOneBy(['label' => 'series-test']);
        self::assertSame('ok', $trial?->getVerdict());
        $chat = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')));
        /** @var array{messages: list<array{role: string, content: string}>} $body */
        $body = json_decode($chat[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringStartsWith("Prompt global.\n\nLeçons, exercices et quiz", $body['messages'][0]['content']);
        self::assertStringNotContainsString('Consigne de cette installation.', $body['messages'][0]['content']);
        self::assertNull(self::getContainer()->get(ModelChoice::class)->additions(), 'Released after the trial.');
    }

    public function testATrialStoppedByTheRateLimitIsQueuedAgainNotCounted(): void
    {
        self::getContainer()->set('clock', new MockClock('2026-12-01 22:13:44'));
        MockOllama::$openRouterChat = $this->refusals();
        $series = $this->series(total: 1, connector: self::openRouter(), model: 'example/small-coder');

        $this->handle($series);

        self::assertSame(0, $this->entityManager()->getRepository(EvalTrial::class)->count(['label' => 'series-test']), 'Not recorded as wrong.');
        $this->entityManager()->refresh($series);
        self::assertSame([0, EvalSeries::RUNNING], [$series->getTrialsDone(), $series->getStatus()]);
        $sent = self::getQueuedMessages('background');
        self::assertCount(1, $sent);
        $again = $sent[0]->getMessage();
        self::assertInstanceOf(EvalTrialRequested::class, $again);
        self::assertSame([self::SCENARIO, 1, 1], [$again->scenario, $again->number, $again->requeues]);
        self::assertSame(EvalTrialHandler::REQUEUE_DELAY_MS, $sent[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testTheCallsOfAnAttemptTheRateLimitStoppedCountInTheSeriesCostAndGoWithIt(): void
    {
        self::getContainer()->set('clock', new MockClock('2026-12-01 22:13:44'));
        MockOllama::$openRouterChat = $this->refusals();
        $series = $this->series(total: 2, maxCost: 0.01, connector: self::openRouter(), model: 'example/small-coder');

        $this->handle($series);

        $attempt = $this->entityManager()->getRepository(EvalAbandonedTrial::class)->findOneBy(['label' => 'series-test']);
        self::assertInstanceOf(EvalAbandonedTrial::class, $attempt);
        self::assertSame([self::SCENARIO, 1], [$attempt->getScenario(), $attempt->getNumber()]);
        // What the attempt spent before the refusal (a first round of the agent, say), and the turn it made.
        $this->entityManager()->persist(new ModelCall(new \DateTimeImmutable(), 'example/small-coder', 0.012, conversationId: $attempt->getConversationId()));
        $this->entityManager()->persist(new TurnMetrics(new \DateTimeImmutable(), 1000, $series->getConnector(), 'example/small-coder', 'answered', 1, 0, [], conversationId: $attempt->getConversationId()));
        $this->entityManager()->flush();
        self::assertEqualsWithDelta(0.012, self::getContainer()->get(EvalTrialRepository::class)->costOf('series-test'), 1e-9);

        // The queued attempt meets the cap the abandoned one spent.
        MockOllama::$openRouterChat = [];
        $this->handle($series, requeues: 1);
        $this->entityManager()->refresh($series);
        self::assertSame(EvalSeries::COST_CAP, $series->getStatus());

        self::getContainer()->get(EvalDeletion::class)->delete([$series]);
        self::assertSame([0, 0], [
            $this->entityManager()->getRepository(EvalAbandonedTrial::class)->count([]),
            $this->entityManager()->getRepository(TurnMetrics::class)->count(['conversationId' => $attempt->getConversationId()]),
        ]);
    }

    public function testATrialWhoseSeriesIsDeletedMeanwhileLeavesNothing(): void
    {
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => 'Nous sommes le mardi 1er décembre 2026.'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 10], \JSON_THROW_ON_ERROR)];
        $series = $this->series(total: 2);
        // Cancelled then deleted from the admin page while the model answers.
        MockOllama::$onRequest = function (string $method, string $url) use ($series): void {
            if (str_ends_with($url, '/api/chat')) {
                self::getContainer()->get(EvalQueue::class)->cancel($series);
                self::assertSame(1, self::getContainer()->get(EvalDeletion::class)->delete([$series]));
            }
        };

        $this->handle($series);

        self::assertSame([0, 0], [
            $this->entityManager()->getRepository(EvalTrial::class)->count(['label' => 'series-test']),
            $this->entityManager()->getRepository(TurnMetrics::class)->count([]),
        ]);
        self::assertDirectoryDoesNotExist(self::getContainer()->get(Transcripts::class)->directoryOf('series-test'));
    }

    public function testACancellationNeverOverwritesASeriesJustDone(): void
    {
        $series = $this->series(total: 1);
        // The page holds the series as it was when it rendered; the worker closes it meanwhile.
        self::getContainer()->get(EvalSeriesRepository::class)->close((int) $series->getId(), EvalSeries::DONE, new \DateTimeImmutable());

        self::getContainer()->get(EvalQueue::class)->cancel($series);

        self::assertSame(EvalSeries::DONE, $series->getStatus());
    }

    public function testACancelledSeriesIsNeverReopenedByTheWorker(): void
    {
        $series = $this->series(total: 2);
        self::getContainer()->get(EvalQueue::class)->cancel($series);
        $repository = self::getContainer()->get(EvalSeriesRepository::class);

        $repository->markRunning((int) $series->getId());
        self::assertFalse($repository->close((int) $series->getId(), EvalSeries::DONE, new \DateTimeImmutable()));

        $this->entityManager()->refresh($series);
        self::assertSame(EvalSeries::CANCELLED, $series->getStatus());
    }

    public function testTheSeriesStopsWhenTheRateLimitKeepsRefusingATrial(): void
    {
        self::getContainer()->set('clock', new MockClock('2026-12-01 22:13:44'));
        MockOllama::$openRouterChat = $this->refusals();
        $series = $this->series(total: 2, connector: self::openRouter(), model: 'example/small-coder');

        $this->handle($series, requeues: EvalTrialHandler::MAX_REQUEUES);

        $this->entityManager()->refresh($series);
        self::assertSame([0, EvalSeries::RATE_LIMITED], [$series->getTrialsDone(), $series->getStatus()]);
        self::assertTrue($series->isClosed(), 'Its other trials are skipped.');
        self::assertSame([], self::getQueuedMessages('background'));
    }

    /**
     * Every send of one trial refused (OpenRouterRateLimitedClient sends a call 1 + MAX_RETRIES times).
     *
     * @return list<MockResponse>
     */
    private function refusals(): array
    {
        return array_map(static fn (): MockResponse => new MockResponse('{"error":{"code":429,"message":"Rate limit exceeded: new-account-rpm/example/small-coder."}}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '5']]), range(0, OpenRouterRateLimitedClient::MAX_RETRIES));
    }

    /**
     * @param string|null           $connector     null: a new Ollama connector
     * @param array<string, string> $systemPrompts locale => hash frozen with the series
     */
    private function series(int $total, ?float $maxCost = null, ?string $connector = null, string $model = 'qwen3:14b', array $systemPrompts = []): EvalSeries
    {
        $series = new EvalSeries('series-test', [self::FILE], $connector ?? self::ollama(), $model, [], 1, $total, $maxCost, null, new \DateTimeImmutable(), $systemPrompts);
        $this->entityManager()->persist($series);
        $this->entityManager()->flush();

        return $series;
    }

    private function handle(EvalSeries $series, int $number = 1, int $requeues = 0): void
    {
        self::getContainer()->get(EvalTrialHandler::class)(new EvalTrialRequested((int) $series->getId(), self::FILE, self::SCENARIO, $number, $requeues));
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
