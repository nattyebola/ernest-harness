<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\ConversationLocks;
use App\Chat\CurrentConversation;
use App\Chat\FailedTurn;
use App\Chat\LivePublisher;
use App\Chat\OrphanTurnReaper;
use App\Chat\TurnFailure;
use App\Chat\TurnHeartbeat;
use App\Chat\TurnMetricsRecorder;
use App\Chat\TurnOutcome;
use App\Chat\TurnProgress;
use App\Chat\TurnQueue;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnRequest;
use App\Chat\TurnStatus;
use App\Entity\Conversation;
use App\Entity\TurnMetrics;
use App\Entity\User;
use App\EventListener\OrphanTurnReaperListener;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleAlarmEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\Turbo\Helper\TurboStream;

/**
 * Orphan = a running turn without a heartbeat for TurnHeartbeat::SILENCE seconds: read from the turn table
 * only, never from Messenger's.
 */
final class OrphanTurnReaperTest extends KernelTestCase
{
    use UsesConnectors;

    private const string TURN = '0193d1a0-0000-7000-8000-000000000001';

    /** @var list<Update> */
    private array $published = [];

    private Conversation $conversation;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $this->conversation = new Conversation(Uuid::v7(), $owner, 'Quels sont les fleuves français ?', self::ollama());
        $entityManager->persist($this->conversation);
        $entityManager->flush();
        $this->progress()->start($this->conversation, self::TURN, 'Bonjour');
    }

    public function testARunningTurnWithoutHeartbeatFailsAndLeavesThePage(): void
    {
        $this->running(silentFor: 120);

        self::assertSame(1, $this->reaper()->reap());

        self::assertCount(1, $this->published);
        self::assertSame(TurboStream::action('live_render', '#conversation', ''), $this->published[0]->getData(), 'The page re-renders: the turn is gone, the failure shows.');
        self::assertSame([], $this->progress()->active($this->conversation->getId()), 'On reload too, no more waiting bubble.');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $this->progress()->lastFailure($this->conversation->getId()), 'Never started: the question shows with the failure.');
        self::assertSame(TurnStatus::Failed, self::getContainer()->get(TurnRepository::class)->get(self::TURN)?->getStatus());

        $metrics = self::getContainer()->get(EntityManagerInterface::class)->getRepository(TurnMetrics::class)->findBy(['turnId' => self::TURN]);
        self::assertCount(1, $metrics, 'Its turn_metrics row: TurnRunner never finished it.');
        self::assertSame(TurnOutcome::FAILED, $metrics[0]->getOutcome());
        self::assertSame(0, $metrics[0]->getModelCalls());

        $lock = self::getContainer()->get(ConversationLocks::class)->of($this->conversation->getId());
        self::assertTrue($lock->acquire(), 'The lock taken during the cleanup is released.');
        $lock->release();
    }

    public function testATurnThatStillBeatsIsLeftAlone(): void
    {
        $this->running(silentFor: 30);

        self::assertSame(0, $this->reaper()->reap());

        self::assertSame([], $this->published);
        self::assertCount(1, $this->progress()->active($this->conversation->getId()));
    }

    public function testAQueuedTurnIsNotAnOrphan(): void
    {
        self::assertSame(0, $this->reaper()->reap(), 'Never taken: it is simply waiting for a worker.');
        self::assertSame(0, self::getContainer()->get(TurnQueue::class)->placeOf(self::TURN)['ahead'] ?? null);
    }

    /**
     * Its message could not be read and went to "failed", or was deleted there: the turn waited forever, and counted
     * ahead of every other account's turn.
     */
    public function testATurnQueuedForLongWhileTheWorkerIsIdleHasLostItsMessage(): void
    {
        $this->queuedFor(120);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $other = new Conversation(Uuid::v7(), $this->conversation->getOwner(), 'Une autre', self::ollama());
        $entityManager->persist($other);
        $entityManager->flush();
        $this->progress()->start($other, '0193d1a0-0000-7000-8000-000000000002', 'Et moi ?');
        self::assertSame(1, self::getContainer()->get(TurnQueue::class)->placeOf('0193d1a0-0000-7000-8000-000000000002')['ahead'] ?? null);

        self::assertSame(0, $this->reaper()->reap(idle: false), 'A busy worker may still have it ahead in its queue.');
        $listener = new OrphanTurnReaperListener($this->reaper(), new NativeClock());
        $listener->onWorkerRunning(new WorkerRunningEvent(new Worker(['async' => new InMemoryTransport()], new MessageBus()), true));

        self::assertSame(TurnStatus::Failed, self::getContainer()->get(TurnRepository::class)->get(self::TURN)?->getStatus());
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $this->progress()->lastFailure($this->conversation->getId()), 'Never started: the question shows with the failure.');
        self::assertSame(0, self::getContainer()->get(TurnQueue::class)->placeOf('0193d1a0-0000-7000-8000-000000000002')['ahead'] ?? null, 'No longer ahead of anyone.');
        self::assertCount(1, $this->progress()->active($other->getId()), 'A turn sent a moment ago is simply waiting.');
        $metrics = $entityManager->getRepository(TurnMetrics::class)->findBy(['turnId' => self::TURN]);
        self::assertCount(1, $metrics);
        self::assertSame(TurnOutcome::FAILED, $metrics[0]->getOutcome());
    }

    /**
     * One worker, restarted mid-turn: the conversation's next message came before the reaper's next run. The orphan is
     * closed in the history before the next turn reads it, not after.
     */
    public function testTheConversationsNextTurnClosesItsOrphanFirst(): void
    {
        $this->running(silentFor: 120, storedBefore: 0);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls scratch']);
        $store->save(MessageBag::forId($this->conversation->getId(), Message::ofUser('Bonjour'), Message::ofAssistant($ls), Message::ofToolCall($ls, 'a.txt')));

        $this->reaper()->reapIn($this->conversation);

        $last = array_last($store->load($this->conversation->getId())->getMessages());
        self::assertSame(TurnFailure::FAILED, null === $last ? null : FailedTurn::kindOf($last));
        self::assertSame(TurnStatus::Failed, self::getContainer()->get(TurnRepository::class)->get(self::TURN)?->getStatus());
    }

    public function testTheConversationsNextTurnLeavesATurnThatStillBeatsAlone(): void
    {
        $this->running(silentFor: 30, storedBefore: 0);

        $this->reaper()->reapIn($this->conversation);

        self::assertSame(TurnStatus::Running, self::getContainer()->get(TurnRepository::class)->get(self::TURN)?->getStatus());
    }

    /**
     * Removing an orphan moves the waiting turns up at once, without waiting for the worker to pick up the next turn.
     */
    public function testRemovingAnOrphanMovesTheWaitingTurnsUp(): void
    {
        $this->running(silentFor: 120);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $waiting = new Conversation(Uuid::v7(), $this->conversation->getOwner(), 'En attente', self::ollama());
        $entityManager->persist($waiting);
        $entityManager->flush();
        $this->progress()->start($waiting, '0193d1a0-0000-7000-8000-000000000002', 'Bonjour');
        self::assertSame(1, self::getContainer()->get(TurnQueue::class)->placeOf('0193d1a0-0000-7000-8000-000000000002')['ahead'] ?? null);

        self::assertSame(1, $this->reaper()->reap());

        self::assertCount(2, $this->published, 'The failed turn, then the waiting one.');
        self::assertSame(TurboStream::action('live_render', '#turn-0193d1a0-0000-7000-8000-000000000002', ''), $this->published[1]->getData());
        self::assertSame(0, self::getContainer()->get(TurnQueue::class)->placeOf('0193d1a0-0000-7000-8000-000000000002')['ahead'] ?? null, 'The orphan no longer counts as running: "your request is next".');
    }

    /**
     * The worker died after saving the question and a tool round. The history closes the turn.
     */
    public function testAStartedOrphanIsClosedInTheHistory(): void
    {
        $this->running(silentFor: 120, storedBefore: 0);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls scratch']);
        $store->save(MessageBag::forId($this->conversation->getId(), Message::ofUser('Bonjour'), Message::ofAssistant($ls), Message::ofToolCall($ls, 'a.txt')));

        self::assertSame(1, $this->reaper()->reap());

        $last = array_last($store->load($this->conversation->getId())->getMessages());
        self::assertSame(TurnFailure::FAILED, null === $last ? null : FailedTurn::kindOf($last));
        self::assertNull($this->progress()->lastFailure($this->conversation->getId()), 'The thread shows the stored note: no second one.');
    }

    /**
     * Several workers: the conversation's next turn already runs in another worker. The orphan fails, but the history
     * it shares with the running turn is left alone; the failure shows as the turn's note.
     */
    public function testAnOrphanNeverWritesTheHistoryOfARunningTurn(): void
    {
        $this->running(silentFor: 120, storedBefore: 0);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($this->conversation->getId(), Message::ofUser('Bonjour')));
        $running = self::getContainer()->get(ConversationLocks::class)->of($this->conversation->getId());
        $running->acquire();

        try {
            self::assertSame(1, $this->reaper()->reap());
        } finally {
            $running->release();
        }

        self::assertCount(1, $store->load($this->conversation->getId()), 'Untouched.');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, null), $this->progress()->lastFailure($this->conversation->getId()));
    }

    /**
     * A worker only frozen for a while, then alive again: the reaper's verdict stays, and Messenger's second delivery of
     * the message (redeliver_timeout) is skipped.
     */
    public function testALateWorkerCannotOverwriteTheVerdictNorRunTheTurnAgain(): void
    {
        $this->running(silentFor: 120);
        self::assertSame(1, $this->reaper()->reap());

        self::assertFalse($this->progress()->finish(self::TURN, TurnStatus::Finished), 'Its end is refused.');
        self::assertFalse(self::getContainer()->get(TurnRepository::class)->beat(self::TURN), 'So is its heartbeat.');
        self::assertFalse($this->progress()->claim(self::TURN), 'The message handed out again is skipped: nothing in "Failures".');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $this->progress()->lastFailure($this->conversation->getId()));
        self::assertSame(TurnFailure::FAILED, $this->progress()->stopKind(self::TURN), 'It stops at its next check, rather than call the model again.');
    }

    /**
     * The late worker's TurnRunner records the turn's figures: they replace the reaper's row, written without them.
     */
    public function testALateWorkersFiguresReplaceTheReapersRow(): void
    {
        $this->running(silentFor: 120);
        self::assertSame(1, $this->reaper()->reap());
        $current = self::getContainer()->get(CurrentConversation::class);
        $current->set($this->conversation, self::TURN);

        try {
            self::getContainer()->get(TurnMetricsRecorder::class)->record(
                new TurnRequest($this->conversation->getConnector(), $this->conversation->getId(), Message::ofUser('Bonjour'), 0, 'fr', 'Europe/Paris'),
                new \DateTimeImmutable('-3 minutes'),
                180_000,
                TurnOutcome::STOPPED,
            );
        } finally {
            $current->reset();
        }

        $metrics = self::getContainer()->get(EntityManagerInterface::class)->getRepository(TurnMetrics::class)->findBy(['turnId' => self::TURN]);
        self::assertCount(1, $metrics, 'One row per turn.');
        self::assertSame(TurnOutcome::STOPPED, $metrics[0]->getOutcome());
    }

    public function testTheHeartbeatKeepsTheTurnAlive(): void
    {
        $this->running(silentFor: 120);
        $heartbeat = self::getContainer()->get(TurnHeartbeat::class);
        $heartbeat->start(self::TURN);

        try {
            // The SIGALRM of messenger:consume --keepalive=30, as Symfony's console dispatches it (TurnHeartbeatListener).
            self::getContainer()->get('event_dispatcher')->dispatch(new ConsoleAlarmEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput()));
        } finally {
            $heartbeat->reset();
        }

        self::assertSame(0, $this->reaper()->reap());
    }

    public function testTurnsThatEndedMoreThanADayAgoAreDeleted(): void
    {
        $this->running(silentFor: 0);
        self::assertTrue($this->progress()->finish(self::TURN, TurnStatus::Finished));
        $this->progress()->start($this->conversation, '0193d1a0-0000-7000-8000-000000000002', 'Et ensuite ?');
        self::assertTrue($this->progress()->claim('0193d1a0-0000-7000-8000-000000000002'));
        self::assertTrue($this->progress()->finish('0193d1a0-0000-7000-8000-000000000002', TurnStatus::Failed, new TurnFailure(TurnFailure::FAILED, null)));
        $this->dbal()->executeStatement(
            'UPDATE turn SET finished_at = ? WHERE id = ?',
            [new \DateTimeImmutable('-25 hours'), self::TURN],
            ['datetimetz_immutable', 'guid'],
        );

        $this->reaper()->reap();

        self::assertNull(self::getContainer()->get(TurnRepository::class)->get(self::TURN), 'Its question goes with it.');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, null), $this->progress()->lastFailure($this->conversation->getId()), 'The latest one still shows its note.');
    }

    public function testOnlyTheAsyncWorkerLooksForOrphansWhenItStarts(): void
    {
        $this->running(silentFor: 120);
        $listener = new OrphanTurnReaperListener($this->reaper(), new NativeClock());
        $bus = new MessageBus();

        $listener->onWorkerStarted(new WorkerStartedEvent(new Worker(['failed' => new InMemoryTransport()], $bus)));
        self::assertCount(1, $this->progress()->active($this->conversation->getId()), 'messenger:failed:retry does not touch turns.');

        $listener->onWorkerStarted(new WorkerStartedEvent(new Worker(['async' => new InMemoryTransport()], $bus)));
        self::assertSame([], $this->progress()->active($this->conversation->getId()), 'The restarting worker cleans up what the previous one left behind.');
    }

    /**
     * Like a worker that took the turn, then beat for the last time this long ago.
     */
    private function running(int $silentFor, ?int $storedBefore = null): void
    {
        self::assertTrue($this->progress()->claim(self::TURN));
        if (null !== $storedBefore) {
            $this->progress()->begin(self::TURN, $storedBefore);
        }
        $this->dbal()->executeStatement(
            'UPDATE turn SET heartbeat_at = ? WHERE id = ?',
            [new \DateTimeImmutable(\sprintf('-%d seconds', $silentFor)), self::TURN],
            ['datetimetz_immutable', 'guid'],
        );
    }

    /**
     * Like a turn sent this long ago, that no worker took.
     */
    private function queuedFor(int $seconds): void
    {
        $this->dbal()->executeStatement(
            'UPDATE turn SET queued_at = ? WHERE id = ?',
            [new \DateTimeImmutable(\sprintf('-%d seconds', $seconds)), self::TURN],
            ['datetimetz_immutable', 'guid'],
        );
    }

    private function progress(): TurnProgress
    {
        return self::getContainer()->get(TurnProgress::class);
    }

    private function dbal(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function reaper(): OrphanTurnReaper
    {
        $container = self::getContainer();
        $hub = new MockHub('http://hub/.well-known/mercure', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->published[] = $update;

            return 'id';
        });
        $live = new LivePublisher($hub, new NullLogger());

        return new OrphanTurnReaper(
            $container->get(TurnRepository::class),
            $this->progress(),
            $container->get(ConversationLocks::class),
            $live,
            new TurnQueuePublisher($container->get(TurnQueue::class), $live),
            $container->get(FailedTurn::class),
            $container->get(TurnMetricsRecorder::class),
            new NativeClock(),
            new NullLogger(),
        );
    }
}
