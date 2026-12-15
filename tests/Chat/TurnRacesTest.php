<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\ConversationBusyException;
use App\Chat\ConversationDeleter;
use App\Chat\MessageSender;
use App\Chat\TurnStatus;
use App\Entity\Conversation;
use App\Entity\Turn;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

/**
 * Two transactions at the same moment on one conversation, decided by PostgreSQL: the other one is a process of its own
 * that holds its rows for a second. Outside the tests' rolled back transaction, whose rows another connection never
 * sees.
 */
#[SkipDatabaseRollback]
final class TurnRacesTest extends KernelTestCase
{
    use UsesConnectors;

    private const string TURN = '0193d1a0-0000-7000-8000-000000000001';

    private Conversation $conversation;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('courses@example.test');
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $this->conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($this->conversation);
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        // Committed: nothing else removes them.
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM "user"');
        $connection->executeStatement('DELETE FROM connector');
        $connection->executeStatement('DELETE FROM ai_conversations');
        parent::tearDown();
    }

    public function testTheIndexDecidesBetweenTwoSendsAtTheSameMoment(): void
    {
        $other = $this->meanwhile(\sprintf("INSERT INTO turn (id, conversation_id, status, question, queued_at) VALUES ('%s', '%s', 'queued', 'Le premier', NOW())", self::TURN, $this->conversation->getId()->toRfc4122()));

        try {
            // refusal() would have said yes: the other turn is not committed yet.
            self::assertFalse($this->turns()->hasActiveIn($this->conversation));
            self::getContainer()->get(MessageSender::class)->send($this->conversation, 'Le second');
            self::fail('The second one gives way.');
        } catch (ConversationBusyException) {
        }

        self::assertSame(0, $other->wait());
        self::assertSame(['Le premier'], array_map(static fn (Turn $turn): string => $turn->getQuestion(), $this->turns()->findAll()));
        self::assertQueuedMessageCount(0, 'async');
    }

    public function testADeletionWaitsForTheWorkerTakingTheTurnThenGivesWay(): void
    {
        $this->turns()->add($this->conversation, self::TURN, 'Bonjour');
        $other = $this->meanwhile(\sprintf("UPDATE turn SET status = 'running', heartbeat_at = NOW() WHERE id = '%s'", self::TURN));

        try {
            self::getContainer()->get(ConversationDeleter::class)->delete($this->conversation);
            self::fail('A turn runs.');
        } catch (ConversationBusyException) {
        }

        self::assertSame(0, $other->wait());
        self::assertSame(TurnStatus::Running, $this->turns()->get(self::TURN)?->getStatus());
    }

    public function testAWorkerTakingATurnBeingDeletedFindsItGone(): void
    {
        $this->turns()->add($this->conversation, self::TURN, 'Bonjour');
        $other = $this->meanwhile(\sprintf("DELETE FROM conversation WHERE id = '%s'", $this->conversation->getId()->toRfc4122()));

        self::assertFalse($this->turns()->claim(self::TURN));

        self::assertSame(0, $other->wait());
    }

    /**
     * The message is sent while the conversation is being deleted: it waits for the deletion, then fails on it.
     */
    public function testAMessageSentToAConversationBeingDeletedLeavesNoTurn(): void
    {
        $other = $this->meanwhile(\sprintf("DELETE FROM conversation WHERE id = '%s'", $this->conversation->getId()->toRfc4122()));

        try {
            self::getContainer()->get(MessageSender::class)->send($this->conversation, 'Trop tard');
            self::fail('Its conversation is gone.');
        } catch (DbalException) {
        }

        self::assertSame(0, $other->wait());
        self::assertSame([], $this->turns()->findAll());
        self::assertQueuedMessageCount(0, 'async');
    }

    /**
     * Another process runs this statement and commits it a second later (one transaction: PostgreSQL's simple query
     * protocol). Returns once it holds its rows.
     */
    private function meanwhile(string $sql): Process
    {
        $process = new Process(['php', 'bin/console', 'dbal:run-sql', $sql.'; SELECT pg_sleep(1)'], self::getContainer()->getParameter('kernel.project_dir'));
        $process->start();
        $connection = self::getContainer()->get(Connection::class);
        while (false === $connection->fetchOne("SELECT pid FROM pg_stat_activity WHERE wait_event = 'PgSleep' AND datname = current_database()")) {
            self::assertTrue($process->isRunning(), $process->getErrorOutput());
            usleep(20_000);
        }

        return $process;
    }

    private function turns(): TurnRepository
    {
        return self::getContainer()->get(TurnRepository::class);
    }
}
