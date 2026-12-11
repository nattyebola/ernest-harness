<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Chat\TurnHeartbeat;
use Symfony\Component\Console\Event\ConsoleAlarmEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The SIGALRM that `messenger:consume --keepalive=30` raises every 30 s beats for the running turn, even while a model
 * call blocks the worker for minutes (like WorkerHeartbeatListener for the container's healthcheck).
 */
final readonly class TurnHeartbeatListener
{
    public function __construct(private TurnHeartbeat $heartbeat)
    {
    }

    #[AsEventListener(ConsoleAlarmEvent::class)]
    public function __invoke(): void
    {
        $this->heartbeat->beat();
    }
}
