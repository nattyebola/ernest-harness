<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\TurnProgress;
use App\Security\ConversationAccess;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The text a running turn is writing, child of Turn, at the end of its bubble.
 *
 * Re-rendered alone at each text tick (live_render on #turn-answer-{turnId}, up to 5 times a second): it reads the
 * turn's progress only, never the message store, and sends back the text alone, not the whole bubble.
 * Turn re-renders it at each round, when the text restarts and the ids of its blocks move on ($prefix).
 */
#[AsLiveComponent]
final class TurnAnswer
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $conversationId = '';

    #[LiveProp]
    public string $turnId = '';

    /** Makes the ids of the text's blocks unique: they follow the bubble's stored parts (chat/_part.html.twig). */
    #[LiveProp]
    public string $prefix = '';

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly TurnProgress $progress,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->access->get($this->conversationId);
    }

    /**
     * Empty before the model writes, between two rounds and once the turn is over.
     */
    public function getText(): string
    {
        // From turns.cache only: no read of the turn table five times a second.
        return $this->progress->partialText($this->turnId);
    }
}
