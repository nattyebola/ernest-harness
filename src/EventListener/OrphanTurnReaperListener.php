<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Chat\OrphanTurnReaper;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Worker;

/**
 * Triggers the search for orphan turns in the worker consuming "async": at startup (typical case: the previous worker
 * has just been killed), then every INTERVAL seconds between two messages, busy or idle (one indexed query on the turn
 * table: a queue that never empties must not hide an orphan). Turns that lost their message are looked for only when
 * the worker is idle.
 */
final class OrphanTurnReaperListener
{
    private const int INTERVAL = 60;

    private ?int $lastRun = null;

    public function __construct(
        private readonly OrphanTurnReaper $reaper,
        private readonly ClockInterface $clock,
    ) {
    }

    #[AsEventListener]
    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        // Not idle yet: it has not looked at its queues.
        $this->run($event->getWorker(), idle: false);
    }

    #[AsEventListener]
    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if ($this->clock->now()->getTimestamp() - ($this->lastRun ?? 0) >= self::INTERVAL) {
            // Idle: none of its transports had a message, so a turn queued for long has lost its own.
            $this->run($event->getWorker(), $event->isWorkerIdle());
        }
    }

    private function run(Worker $worker, bool $idle): void
    {
        // messenger:failed:retry and the other transports also start a worker: only "async" carries turns.
        if (!\in_array('async', $worker->getMetadata()->getTransportNames(), true)) {
            return;
        }

        $this->lastRun = $this->clock->now()->getTimestamp();
        $this->reaper->reap($idle);
    }
}
