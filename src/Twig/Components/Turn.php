<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\TranscriptBuilder;
use App\Chat\TranscriptEntry;
use App\Chat\TurnProgress;
use App\Chat\TurnQueue;
use App\Chat\TurnState;
use App\Entity\Conversation;
use App\Security\ConversationAccess;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * A turn sent and not finished, child of ConversationView: the question, what the turn already stored
 * (tool rounds), the calls of the current round, the answer being written.
 *
 * Re-rendered alone when the worker signals this turn (live_render on #turn-{turnId}), a few times a second
 * while the model writes: only this fragment travels, not the whole thread.
 */
#[AsLiveComponent]
final class Turn
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $conversationId = '';

    #[LiveProp]
    public string $turnId = '';

    private ?Conversation $conversation = null;

    /** Read once per render: the template asks for it several times. */
    private ?TurnState $state = null;

    /** @var list<TranscriptEntry>|null */
    private ?array $entries = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly TurnProgress $progress,
        private readonly TranscriptBuilder $transcript,
        private readonly TurnQueue $queue,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    /**
     * Null once the turn is finished: the parent re-renders and the thread shows the stored answer.
     */
    public function getState(): ?TurnState
    {
        // Only a turn of the conversation the user may open.
        return $this->state ??= $this->progress->state($this->turnId, $this->conversation()->getId());
    }

    /**
     * @return list<TranscriptEntry> what this turn stored so far (question, tool rounds, retries)
     */
    public function getEntries(): array
    {
        // Built once per render: the template asks for the entries and the parts.
        if (null === $this->entries) {
            $state = $this->getState();
            $this->entries = null !== $state?->storedBefore ? $this->transcript->build($this->conversation(), $state->storedBefore) : [];
        }

        return $this->entries;
    }

    /**
     * What goes in the turn's bubble from what it stored so far: its texts, tool calls (grouped) and the harness's
     * notes, as the thread will show them once the turn is over (TranscriptBuilder::fold()).
     *
     * @return list<TranscriptEntry>
     */
    public function getParts(): array
    {
        return $this->transcript->parts(array_values(array_filter(
            $this->getEntries(),
            static fn (TranscriptEntry $entry): bool => \in_array($entry->kind, TranscriptEntry::AGENT_KINDS, true),
        )));
    }

    /**
     * Turns that will run before this one and how many are of this conversation, null once it is picked up (or when
     * the queue cannot be read).
     *
     * @return array{ahead: int, own: int}|null
     */
    public function getQueued(): ?array
    {
        return ($this->getState()?->started() ?? true) ? null : $this->queue->placeOf($this->turnId);
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
