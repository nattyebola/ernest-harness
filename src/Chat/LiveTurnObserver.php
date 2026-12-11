<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\ClockInterface;

/**
 * The worker's view of a turn (AgentTurnHandler): it writes the turn's progress (TurnProgress), signals the page
 * through Mercure (LivePublisher) and beats for the turn. One per turn, built by the handler.
 */
final class LiveTurnObserver implements TurnObserver
{
    // Batches text chunks: one progress write and one Mercure signal every 200 ms rather than one per token.
    private const float PUBLISH_INTERVAL = 0.2;

    private float $lastPublish = 0.0;
    private string $published = '';
    // Stop requests are read from the database at most once per PUBLISH_INTERVAL while the model writes.
    private float $lastStopCheck = 0.0;
    private bool $stopped = false;

    /**
     * @param \Closure(): void $beat beats for the turn (TurnHeartbeat), which refreshes its conversation's lock
     */
    public function __construct(
        private readonly Conversation $conversation,
        private readonly string $turnId,
        private readonly TurnProgress $progress,
        private readonly LivePublisher $live,
        private readonly \Closure $beat,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The turn beats before each model call and each tool: a long turn stays protected (deletion,
     * OrphanTurnReaper). Not on every token: that would be one database write per token.
     */
    public function beforeModelCall(): void
    {
        // A fresh read of the stop request right after (stopRequested()): the model call may start a long wait.
        $this->lastStopCheck = 0.0;
        // This call's text starts from nothing: its first tick re-renders the whole turn again (publish()).
        $this->published = '';
        $this->lastPublish = 0.0;
        ($this->beat)();
        // The agent has just saved the history: the turn shows it from the store, the gauges and the files follow.
        // The text being written is emptied (roundSaved()): its own component re-renders too.
        $this->progress->roundSaved($this->turnId);
        $this->live->refresh($this->conversation, LivePublisher::turn($this->turnId), LivePublisher::turnAnswer($this->turnId), LivePublisher::CONTEXT, LivePublisher::FILES, LivePublisher::FILE_MANAGER);
    }

    public function beforeToolCall(ToolCall $call): void
    {
        // Same for a tool: a stop asked while it runs interrupts its command in the sandbox (StopSignal, RunCommand).
        $this->lastStopCheck = 0.0;
        ($this->beat)();
        $this->progress->toolAnnounced($this->turnId, $this->live->elementId($call), $call);
        $this->live->refresh($this->conversation, LivePublisher::turn($this->turnId));
    }

    public function text(string $text, bool $complete): void
    {
        if ($complete) {
            // The last chunks arrived within the interval: the full text, while the guards check it (possible retry).
            if ($text !== $this->published) {
                $this->publish($text);
            }
            // A retry starts a new agent call, published from scratch.
            $this->published = '';
            $this->lastPublish = 0.0;

            return;
        }
        if ($this->seconds() - $this->lastPublish >= self::PUBLISH_INTERVAL) {
            $this->publish($text);
            $this->lastPublish = $this->seconds();
        }
    }

    public function retrying(TurnRetry $retry): void
    {
        // Nothing to signal: the retry message is stored before the next model call, which signals the turn.
    }

    public function stopRequested(): bool
    {
        if (!$this->stopped && $this->seconds() - $this->lastStopCheck >= self::PUBLISH_INTERVAL) {
            $this->lastStopCheck = $this->seconds();
            $this->stopped = $this->progress->stopRequested($this->turnId);
        }

        return $this->stopped;
    }

    public function stopKind(): string
    {
        return $this->progress->stopKind($this->turnId) ?? TurnFailure::STOPPED;
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private function publish(string $text): void
    {
        $this->progress->text($this->turnId, $text);
        // Re-rendering the whole turn costs its size (77 KB for 30 commands), 5 times a second. Only the
        // first text of a model call re-renders the turn, whose bubble may not exist yet; then only TurnAnswer.
        $targets = '' === $this->published
            ? [LivePublisher::turn($this->turnId), LivePublisher::turnAnswer($this->turnId)]
            : [LivePublisher::turnAnswer($this->turnId)];
        $this->live->refresh($this->conversation, ...$targets);
        $this->published = $text;
    }
}
