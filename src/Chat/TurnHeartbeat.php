<?php

declare(strict_types=1);

namespace App\Chat;

use App\Repository\TurnRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The worker's sign of life for the turn it runs (turn.heartbeat_at), which also keeps its conversation's lock: beaten
 * before each model call and tool (LiveTurnObserver), every second while the turn waits for that lock
 * (AgentTurnHandler), and every 30 s by the SIGALRM of `messenger:consume --keepalive=30` (TurnHeartbeatListener),
 * which also comes during a model call that blocks for minutes. A running turn without a beat for SILENCE seconds is an
 * orphan (OrphanTurnReaper), and its lock has expired by then.
 *
 * State in a shared service: set and cleared by AgentTurnHandler around the turn, ResetInterface as a safety net.
 */
final class TurnHeartbeat implements ResetInterface
{
    // Three beats of the alarm missed, like the worker's healthcheck.
    public const float SILENCE = 90.0;

    private ?string $turnId = null;
    private ?SharedLockInterface $lock = null;

    public function __construct(
        private readonly TurnRepository $turns,
        #[Target('agent')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function start(string $turnId): void
    {
        $this->turnId = $turnId;
        $this->lock = null;
    }

    /**
     * The conversation's lock, once the turn holds it: refreshed with each beat.
     */
    public function hold(SharedLockInterface $lock): void
    {
        $this->lock = $lock;
    }

    /**
     * Never throws: it may run from a signal handler, in the middle of any code of the worker (a transaction the
     * database aborted included), where an exception would surface at a random place.
     */
    public function beat(): void
    {
        if (null === $this->turnId) {
            return;
        }
        try {
            if (!$this->turns->beat($this->turnId)) {
                // The worker stops at its next stop check (TurnProgress::stopKind()): the reaper's verdict is written.
                $this->logger->warning('Heartbeat of turn {turn} refused: it is no longer running (taken for an orphan?).', ['turn' => $this->turnId]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Heartbeat of turn {turn} not written: {error}', ['turn' => $this->turnId, 'error' => $e->getMessage()]);
        }
        // Apart from the database: one of the two failing must not let the other lapse.
        try {
            $this->lock?->refresh();
        } catch (\Throwable $e) {
            $this->logger->warning('Lock of turn {turn} not refreshed: {error}', ['turn' => $this->turnId, 'error' => $e->getMessage()]);
        }
    }

    public function reset(): void
    {
        $this->turnId = null;
        $this->lock = null;
    }
}
