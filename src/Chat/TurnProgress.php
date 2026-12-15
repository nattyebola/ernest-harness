<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Turn;
use App\Repository\TurnRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * What a turn shows while it runs, shared between the site and the worker: the text being written and the calls
 * announced, in turns.cache (up to five writes a second, deleted at the end; their loss costs nothing, the next tick
 * writes them again), and what combines them with the turn's row (TurnRepository) and the history for the page's Live
 * Components (ConversationView, Turn, TurnAnswer). What only concerns the row goes through TurnRepository.
 *
 * The worker only writes here, then signals "this changed" through Mercure (LivePublisher): one source of truth, the
 * same templates live and on reload.
 */
final readonly class TurnProgress
{
    public function __construct(
        private TurnRepository $turns,
        #[Target('turns.cache')]
        private CacheItemPoolInterface $cache,
        private MessageStoreInterface $store,
    ) {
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
     * The turn ends (TurnRepository::finish()), its text with it.
     *
     * @param ?string          $failure a TurnFailure kind, null when it answered
     * @param list<TurnStatus> $from
     */
    public function finish(string $turnId, TurnStatus $status, ?string $failure = null, array $from = [TurnStatus::Running], ?\DateTimeImmutable $silentSince = null): bool
    {
        $finished = $this->turns->finish($turnId, $status, $failure, $from, $silentSince);
        if ($finished) {
            $this->cache->deleteItem($this->textKey($turnId));
        }

        return $finished;
    }

    /**
     * The conversation's turn queued or running, if any.
     */
    public function active(Uuid $conversationId): ?TurnState
    {
        $turn = $this->turns->active($conversationId);

        return $turn instanceof Turn ? $this->stateOf($turn) : null;
    }

    /**
     * The turn while it is queued or running, null once it ended (or in another conversation, when one is given).
     */
    public function state(string $turnId, ?Uuid $conversationId = null): ?TurnState
    {
        $turn = $this->turns->get($turnId);
        if (!$turn?->getStatus()->isActive() || ($conversationId instanceof Uuid && !$turn->getConversation()->getId()->equals($conversationId))) {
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
     * The failure note shown under the thread: the conversation's latest turn's, unless the history closes that turn
     * itself (FailedTurn, shown in the thread), with its question when the history does not hold it. A newer message
     * hides it.
     */
    public function lastFailure(UuidV7 $conversationId): ?TurnFailure
    {
        $turn = $this->turns->latest($conversationId);
        $kind = $turn?->getFailure();
        // Stopped by the user before it started: nothing to say, they asked.
        if (null === $kind || (TurnFailure::STOPPED === $kind && null === $turn->getStoredBefore())) {
            return null;
        }
        $stored = null === $turn->getStoredBefore() ? [] : \array_slice($this->store->load($conversationId)->getMessages(), $turn->getStoredBefore());

        return array_any($stored, FailedTurn::is(...)) ? null : new TurnFailure($kind, [] === $stored ? $turn->getQuestion() : null);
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
        $this->cache->save($item->set($change(\is_array($state) ? $state : [])));
    }

    private function textKey(string $turnId): string
    {
        return 'turn_text_'.str_replace('-', '', $turnId);
    }
}
