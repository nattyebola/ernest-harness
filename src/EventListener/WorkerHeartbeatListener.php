<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\Console\Event\ConsoleAlarmEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * The heartbeat of a Messenger worker: a file touched while it lives, whose age the worker's Docker healthcheck reads
 * (compose.yaml).
 *
 * Touched at each loop of the worker (about every second when idle) and, during a message, by the SIGALRM that
 * `messenger:consume --keepalive=30` raises every 30 s: a turn of several minutes keeps the worker healthy, a frozen
 * process stops touching the file. The signal also cuts sleeps short: see UninterruptedClock.
 */
final readonly class WorkerHeartbeatListener
{
    public function __construct(
        private Filesystem $filesystem,
        #[Autowire(param: 'app.worker_heartbeat')]
        private string $file,
    ) {
    }

    #[AsEventListener(WorkerRunningEvent::class)]
    #[AsEventListener(ConsoleAlarmEvent::class)]
    public function beat(): void
    {
        $this->filesystem->touch($this->file);
    }
}
