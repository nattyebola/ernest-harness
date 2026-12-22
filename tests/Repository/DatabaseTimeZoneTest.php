<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Chat\TurnOutcome;
use App\Entity\EvalSeries;
use App\Entity\SystemPrompt;
use App\Entity\TurnMetrics;
use App\Message\OllamaPullRequested;
use App\MessageHandler\OllamaPullHandler;
use App\Model\Connectors;
use App\Repository\ConnectorRepository;
use App\Repository\EvalSeriesRepository;
use App\Repository\TurnMetricsRepository;
use App\SystemPrompt\SystemPrompts;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * PostgreSQL in another time zone than PHP (seen in production: Europe/Paris, PHP in UTC). A date bound without its
 * offset (Types::DATETIME_IMMUTABLE) is read in the server's zone: a series finished before it was created.
 */
final class DatabaseTimeZoneTest extends KernelTestCase
{
    use UsesConnectors;

    protected function setUp(): void
    {
        // LOCAL: until the end of the test's transaction, rolled back.
        self::getContainer()->get(Connection::class)->executeStatement("SET LOCAL TIME ZONE 'Asia/Tokyo'");
        MockOllama::reset();
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    public function testASeriesKeepsTheInstantItFinishedAt(): void
    {
        $now = new \DateTimeImmutable();
        $series = new EvalSeries('series-test', ['evals/sobriete.feature'], self::ollama(), 'qwen3:14b', [], 1, 1, null, null, $now);
        $this->entityManager()->persist($series);
        $this->entityManager()->flush();

        self::getContainer()->get(EvalSeriesRepository::class)->close((int) $series->getId(), EvalSeries::DONE, $now);

        $this->entityManager()->refresh($series);
        self::assertSame($now->getTimestamp(), $series->getFinishedAt()?->getTimestamp());
    }

    public function testAPromptKeepsTheInstantItWasKeptAt(): void
    {
        $hash = self::getContainer()->get(SystemPrompts::class)->remember('Un prompt.');

        $prompt = $this->entityManager()->getRepository(SystemPrompt::class)->findOneBy(['hash' => $hash]);
        self::assertNotNull($prompt);
        self::assertEqualsWithDelta(time(), $prompt->getCreatedAt()->getTimestamp(), 60);
    }

    public function testADownloadedModelDatesItsConnector(): void
    {
        $key = self::ollama('qwen3:14b');
        $connectors = self::getContainer()->get(ConnectorRepository::class);
        $connector = $connectors->findByKey($key);
        self::assertNotNull($connector);
        self::getContainer()->get(Connectors::class)->download($connector, 'qwen3:0.6b', 'admin@example.com');

        self::getContainer()->get(OllamaPullHandler::class)(new OllamaPullRequested((int) $connector->getId(), 'qwen3:0.6b'));

        $this->entityManager()->clear();
        $connector = $connectors->findByKey($key);
        self::assertSame('qwen3:0.6b', $connector?->getModel());
        self::assertEqualsWithDelta(time(), $connector->getUpdatedAt()->getTimestamp(), 60);
    }

    public function testTheTotalsLeaveOutTheTurnsBeforeTheGivenInstant(): void
    {
        $now = new \DateTimeImmutable();
        $this->entityManager()->persist(new TurnMetrics($now->modify('-1 hour'), 1000, self::ollama(), 'qwen3:14b', TurnOutcome::ANSWERED, 1, 0, [], 100, 10));
        $this->entityManager()->flush();
        $metrics = self::getContainer()->get(TurnMetricsRepository::class);

        self::assertArrayHasKey('qwen3:14b', $metrics->answeredTotalsPerModel($now->modify('-2 hours')));
        self::assertSame([], $metrics->answeredTotalsPerModel($now), 'Started an hour before.');
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
