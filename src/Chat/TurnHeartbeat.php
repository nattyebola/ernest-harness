<?php

declare(strict_types=1);

namespace App\Chat;

use App\Repository\TurnRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The worker's sign of life for the turn it runs (turn.heartbeat_at): beaten before each model call and tool
 * (LiveTurnObserver), and every 30 s by the SIGALRM of `messenger:consume --keepalive=30` (TurnHeartbeatListener),
 * which also comes during a model call that blocks for minutes. A running turn without a beat for SILENCE seconds is an
 * orphan (OrphanTurnReaper).
 *
 * State in a shared service: set and cleared by AgentTurnHandler around the turn, ResetInterface as a safety net.
 */
final class TurnHeartbeat implements ResetInterface
{
    // Three beats of the alarm missed, like the worker's healthcheck.
    public const float SILENCE = 90.0;

    private ?string $turnId = null;

    public function __construct(
        private readonly TurnRepository $turns,
        #[Target('agent')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function start(string $turnId): void
    {
        $this->turnId = $turnId;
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
                // The worker stops at its next stop check (TurnRepository::stopKind()): the reaper's verdict is written.
                $this->logger->warning('Heartbeat of turn {turn} refused: it is no longer running (taken for an orphan?).', ['turn' => $this->turnId]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Heartbeat of turn {turn} not written: {error}', ['turn' => $this->turnId, 'error' => $e->getMessage()]);
        }
    }

    public function reset(): void
    {
        $this->turnId = null;
    }
}
