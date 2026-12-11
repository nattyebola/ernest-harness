<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\Turn;
use App\Repository\TurnRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;

/**
 * The turns of the conversations, shared between the site and the worker: what the page's Live Components
 * (ConversationView, Turn, TurnAnswer) render from, with the message store. The worker only writes here, then signals
 * "this changed" through Mercure (LivePublisher). One source of truth, the same templates live and on reload.
 *
 * Two supports, each for a reason (docs/architecture/worker.md):
 * - the turn table (TurnRepository): status, question, where the turn starts in the history, a stop asked, the failure
 *   to show, the worker's heartbeat; every change a conditional UPDATE, so the site and the workers never overwrite
 *   each other;
 * - turns.cache: the text being written and the calls announced, written up to five times a second and thrown away at
 *   the end, whose loss costs nothing (the next tick writes them again).
 */
final readonly class TurnProgress
{
    public function __construct(
        private TurnRepository $turns,
        #[Target('turns.cache')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Site side, before dispatching the turn: the question shows up right away, with its place in the queue. A newer
     * turn also closes the previous failure note (lastFailure()).
     */
    public function start(Conversation $conversation, string $turnId, string $question): void
    {
        $this->turns->add($conversation, $turnId, $question);
        $this->save($this->textKey($turnId), ['text' => '', 'tools' => []]);
    }

    /**
     * Worker side: takes the turn. False when it is no longer queued (stopped meanwhile, taken by another worker, or
     * handed out again by Messenger after its worker died): the message is skipped.
     */
    public function claim(string $turnId): bool
    {
        return $this->turns->claim($turnId);
    }

    /**
     * Worker side, when the turn starts: from here on, stored messages belong to this turn.
     */
    public function begin(string $turnId, int $storedBefore): void
    {
        $this->turns->begin($turnId, $storedBefore);
    }

    public function text(string $turnId, string $text): void
    {
        $this->change($turnId, static fn (array $state): array => ['text' => $text] + $state);
    }

    /**
     * A call announced by the model, shown until its round is saved (roundSaved()).
     */
    public function toolAnnounced(string $turnId, string $elementId, ToolCall $toolCall): void
    {
        $this->change($turnId, static function (array $state) use ($elementId, $toolCall): array {
            $tools = \is_array($state['tools'] ?? null) ? $state['tools'] : [];
            $tools[] = ['id' => $elementId, 'name' => $toolCall->getName(), 'arguments' => $toolCall->getArguments()];

            return ['tools' => $tools] + $state;
        });
    }

    /**
     * The agent saved the round (before the next model call): its calls are in the store now.
     * Also called with the empty-answer retry: the text restarts.
     */
    public function roundSaved(string $turnId): void
    {
        $this->change($turnId, static fn (array $state): array => ['tools' => [], 'text' => ''] + $state);
    }

    /**
     * Site side: the user asked to stop the turn, or an admin turned its connector off. The
     * worker reads it (stopRequested(), stopKind()) and ends the turn. The first stop's kind is kept: the turn ends for
     * the reason that came first.
     *
     * @param string $kind TurnFailure::STOPPED or TurnFailure::MODEL_OFF
     */
    public function requestStop(string $turnId, string $kind = TurnFailure::STOPPED): void
    {
        $this->turns->requestStop($turnId, $kind);
    }

    public function stopRequested(string $turnId): bool
    {
        return null !== $this->stopKind($turnId);
    }

    /**
     * TurnFailure::STOPPED or MODEL_OFF once a stop was asked, null before. FAILED once the turn ended without its
     * worker, or is gone: OrphanTurnReaper took a worker frozen for too long for a dead one and wrote its verdict, so
     * the worker stops rather than call the model again for a turn already over.
     */
    public function stopKind(string $turnId): ?string
    {
        $turn = $this->turns->get($turnId);
        if (!$turn instanceof Turn || !\in_array($turn->getStatus(), TurnStatus::active(), true)) {
            return TurnFailure::FAILED;
        }

        return $turn->getStopRequested();
    }

    /**
     * The turn ends, if it is still in one of these statuses (running, by default: the worker's turn). False when it
     * had already ended: the reaper took a late worker's turn for an orphan, a stop and a pickup raced.
     *
     * @param list<TurnStatus> $from
     */
    public function finish(string $turnId, TurnStatus $status, ?TurnFailure $failure = null, array $from = [TurnStatus::Running]): bool
    {
        $finished = $this->turns->finish($turnId, $status, $failure, $from);
        if ($finished) {
            $this->cache->deleteItem($this->textKey($turnId));
        }

        return $finished;
    }

    /**
     * Queued or running, oldest first.
     *
     * @return list<TurnState>
     */
    public function active(Uuid $conversationId): array
    {
        return array_map($this->stateOf(...), $this->turns->active($conversationId));
    }

    /**
     * The turn while it is queued or running, null once it ended (or in another conversation, when one is given).
     */
    public function state(string $turnId, ?Uuid $conversationId = null): ?TurnState
    {
        $turn = $this->turns->get($turnId);
        if (!$turn instanceof Turn || !\in_array($turn->getStatus(), TurnStatus::active(), true)
            || ($conversationId instanceof Uuid && !$turn->getConversation()->getId()->equals($conversationId))) {
            return null;
        }

        return $this->stateOf($turn);
    }

    /**
     * The text the turn is writing (TurnAnswer, up to five times a second): read from turns.cache only.
     */
    public function partialText(string $turnId): string
    {
        $value = $this->cache->getItem($this->textKey($turnId))->get();

        return \is_array($value) && \is_string($value['text'] ?? null) ? $value['text'] : '';
    }

    /**
     * The failure note shown under the thread: the conversation's latest turn's, once it ended without the history
     * holding it. A newer message hides it.
     */
    public function lastFailure(Uuid $conversationId): ?TurnFailure
    {
        $latest = $this->turns->latest($conversationId);

        return !$latest instanceof Turn || \in_array($latest->getStatus(), TurnStatus::active(), true) ? null : $latest->getFailure();
    }

    private function stateOf(Turn $turn): TurnState
    {
        $value = $this->cache->getItem($this->textKey($turn->getId()))->get();
        $tools = [];
        foreach (\is_array($value) && \is_array($value['tools'] ?? null) ? $value['tools'] : [] as $tool) {
            if (\is_array($tool) && \is_string($tool['id'] ?? null) && \is_string($tool['name'] ?? null) && \is_array($tool['arguments'] ?? null)) {
                /** @var array<string, mixed> $arguments */
                $arguments = $tool['arguments'];
                $tools[] = ['id' => $tool['id'], 'call' => new ToolCall('', $tool['name'], $arguments)];
            }
        }

        return new TurnState(
            $turn->getId(),
            $turn->getQuestion(),
            $turn->getStoredBefore(),
            \is_array($value) && \is_string($value['text'] ?? null) ? $value['text'] : '',
            $tools,
            $turn->getStopRequested(),
        );
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $change the stored array, read back defensively by stateOf()
     */
    private function change(string $turnId, \Closure $change): void
    {
        $item = $this->cache->getItem($this->textKey($turnId));
        $state = $item->get();
        // Finished or expired (or a turn started outside the site, by agent:chat): nothing to show.
        if (!\is_array($state)) {
            return;
        }
        $this->cache->save($item->set($change($state)));
    }

    private function save(string $key, mixed $value): void
    {
        $this->cache->save($this->cache->getItem($key)->set($value));
    }

    private function textKey(string $turnId): string
    {
        return 'turn_text_'.str_replace('-', '', $turnId);
    }
}
