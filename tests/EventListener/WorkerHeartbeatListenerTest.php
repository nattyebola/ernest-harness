<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\WorkerHeartbeatListener;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleAlarmEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The worker's healthcheck (compose.yaml) reads the age of this file: each loop of the worker and each keepalive alarm
 * during a message must make it fresh again.
 */
final class WorkerHeartbeatListenerTest extends KernelTestCase
{
    private string $file;
    private EventDispatcherInterface $dispatcher;

    protected function setUp(): void
    {
        $this->file = self::getContainer()->getParameter('app.worker_heartbeat');
        $this->dispatcher = self::getContainer()->get('event_dispatcher');
    }

    public function testEachLoopOfTheWorkerBeats(): void
    {
        self::assertFileDoesNotExist($this->file);

        // Called directly: dispatching WorkerRunningEvent would also build OrphanTurnReaperListener, whose reaper needs
        // the Doctrine transport ("async" is in memory in tests).
        self::getContainer()->get(WorkerHeartbeatListener::class)->beat();

        self::assertFileExists($this->file);
    }

    public function testTheKeepaliveAlarmBeatsDuringAMessage(): void
    {
        new Filesystem()->touch($this->file, time() - 600);

        $this->dispatcher->dispatch(new ConsoleAlarmEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput()));

        clearstatcache(true, $this->file);
        self::assertGreaterThan(time() - 5, filemtime($this->file));
    }
}
