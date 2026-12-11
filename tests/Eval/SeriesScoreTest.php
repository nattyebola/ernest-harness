<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Entity\Conversation;
use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Entity\ModelCall;
use App\Entity\User;
use App\Eval\SeriesScores;
use App\Model\Connectors;
use App\Model\ModelCatalog;
use App\Repository\ConnectorRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The global score of a finished series: mean of the scenarios' pass rates, an
 * EXTRA trial passing, shown as a percentage with the cost of one trial on the pages "Evals", "OpenRouter" and
 * "Models"; and the default connector chosen on the page "Models".
 */
final class SeriesScoreTest extends WebTestCase
{
    use ClosesSeries;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
    }

    public function testEachScenarioWeighsTheSameAndAnExtraTrialPasses(): void
    {
        $key = self::openRouter();
        // Scenario A: 8 OK, 1 extra, 1 wrong over 10 → 90 %; scenario B: 2 OK over 2 → 100 %. Mean: 95 %, where
        // the share of passed trials would give 11/12.
        $series = $this->series('qwen-done', $key, 'qwen/qwen4-max', [...array_fill(0, 8, ['A', 'ok']), ['A', 'extra'], ['A', 'wrong'], ['B', 'ok'], ['B', 'ok']], cost: 0.024);

        $score = self::getContainer()->get(SeriesScores::class)->of([$series])['qwen-done'] ?? null;

        self::assertNotNull($score);
        self::assertEqualsWithDelta(0.95, $score->rate, 0.0001);
        self::assertSame(95, $score->percent());
        self::assertSame(12, $score->trials);
        self::assertSame(2, $score->scenarios);
        self::assertTrue($score->comparesWith(new \App\Eval\SeriesScore(1.0, 1, 0.0, ['evals/x.feature'], 1)), 'Same files.');
        self::assertFalse($score->comparesWith(new \App\Eval\SeriesScore(1.0, 1, 0.0, ['evals/y.feature'], 1)));
        self::assertTrue(new \App\Eval\SeriesScore(1.0, 1, 0.0, ['b', 'a'], 1)->comparesWith(new \App\Eval\SeriesScore(1.0, 1, 0.0, ['a', 'b'], 1)), 'In any order.');
        self::assertEqualsWithDelta(0.002, $score->costPerTrial, 0.000001);
    }

    public function testOnlyAFinishedSeriesIsScored(): void
    {
        $key = self::openRouter();
        $cancelled = $this->series('cancelled', $key, 'qwen/qwen4-max', [['A', 'ok']], status: EvalSeries::CANCELLED);
        $running = $this->series('running', $key, 'qwen/qwen4-max', [['A', 'ok']], status: EvalSeries::RUNNING);

        self::assertSame([], self::getContainer()->get(SeriesScores::class)->of([$cancelled, $running]), 'Its scenarios ran unevenly.');
    }

    public function testThePagesShowTheScoreOfTheLatestFinishedSeries(): void
    {
        $key = self::openRouter();
        $this->series('older', $key, 'qwen/qwen4-max', [['A', 'wrong']], createdAt: new \DateTimeImmutable('-2 days'));
        $latest = $this->series('newer', $key, 'qwen/qwen4-max', [['A', 'ok'], ['A', 'extra'], ['B', 'wrong'], ['B', 'ok']], cost: 0.01);
        $this->series('still-running', $key, 'qwen/qwen4-max', [['A', 'wrong']], status: EvalSeries::RUNNING);
        $this->client->loginUser($this->admin());

        $models = $this->client->request('GET', '/admin/connectors?connector='.$key);
        self::assertStringContainsString('scored 75% on 2 scenarios · $0.0025/trial', $models->filter('#connector-'.$key)->text(), '(100 % + 50 %) / 2, the running series is not a score.');

        $evals = $this->client->request('GET', '/admin/evals');
        self::assertStringContainsString('75%', $evals->filter('tr:contains("newer")')->text(), 'The list shows the rate alone…');

        $page = $this->client->request('GET', '/admin/evals/'.$latest->getId());
        self::assertStringContainsString('75% on 2 scenarios · $0.0025/trial', $page->filter('.card-body')->text(), '…the series\' band the whole score.');

        $openRouter = $this->client->request('GET', '/admin/openrouter');
        self::assertStringContainsString('scored 75% on 2 scenarios · $0.0025/trial', $openRouter->filter('#openrouter-qwen-qwen4-max')->text());
    }

    public function testTheChosenDefaultConnectorIsTheConsolesAndANewConversationsFirstChoice(): void
    {
        $paid = self::openRouter();
        $local = self::ollama();
        $catalog = self::getContainer()->get(ModelCatalog::class);
        self::assertSame($paid, $catalog->defaultName(), 'Without a choice: the first OpenRouter connector.');

        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', ['selected' => $paid], $this->client);
        self::assertStringContainsString('default', $page->render()->crawler()->filter('#connector-'.$paid)->text());
        $page->call('makeDefault', ['key' => $local]);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame($local, self::getContainer()->get(ModelCatalog::class)->defaultName());
        $crawler = $page->render()->crawler();
        self::assertCount(1, $crawler->filter('#connector-'.$local.' .badge.text-bg-primary'));
        self::assertCount(0, $crawler->filter('#connector-'.$paid.' .badge.text-bg-primary'), 'One default at most.');

        // A new conversation of an account allowed both models starts on the default one.
        $form = $this->createLiveComponent('NewConversation', [], $this->client)->render()->crawler();
        self::assertSame($local, $form->filter('#message_connector')->attr('value'));
        self::assertSame([$local], $form->filter('.composer-agent-menu .dropdown-item[aria-current="true"]')->extract(['data-value']));
    }

    public function testAConnectorWithoutAModelCannotBeTheDefault(): void
    {
        $empty = self::addConnector(\App\Model\ConnectorType::Ollama, null);
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey($empty) ?? throw new \LogicException();

        $this->expectException(\InvalidArgumentException::class);
        self::getContainer()->get(Connectors::class)->makeDefault($connector, 'admin@example.com');
    }

    /**
     * @param list<array{0: string, 1: string}> $trials scenario and verdict of each trial
     */
    private function series(string $label, string $connector, string $model, array $trials, float $cost = 0.0, string $status = EvalSeries::DONE, ?\DateTimeImmutable $createdAt = null): EvalSeries
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $series = new EvalSeries($label, ['evals/x.feature'], $connector, $model, [], 1, \count($trials), null, null, $createdAt ?? new \DateTimeImmutable());
        if (EvalSeries::QUEUED !== $status) {
            $series->start();
        }
        $entityManager->persist($series);
        foreach ($trials as $number => [$scenario, $verdict]) {
            $conversation = Uuid::v7();
            $entityManager->persist(new EvalTrial($label, 'evals/x.feature', $scenario, $number + 1, $connector, $model, $conversation, $verdict, [], new \DateTimeImmutable(), 1000));
            if ($cost > 0) {
                $entityManager->persist(new ModelCall(createdAt: new \DateTimeImmutable(), model: $model, cost: $cost / \count($trials), conversationId: $conversation));
            }
        }
        $entityManager->flush();
        if (!\in_array($status, EvalSeries::OPEN, true)) {
            self::closeSeries($status, $series);
        }

        return $series;
    }

    private function admin(): User
    {
        $user = new User();
        $user->setEmail('admin@example.com');
        $user->setAdmin(true);
        // Both models allowed: the default one is chosen among them.
        $user->setModelAccess(array_fill_keys(self::getContainer()->get(ModelCatalog::class)->names(), true));
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }
}
