<?php

declare(strict_types=1);

namespace App\Chat;

use App\Context\ConversationCompacted;
use App\Entity\Conversation;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Shows a compaction live: the page re-renders the thread and the turn, where the separator is on reload too.
 *
 * Outside a worker turn (agent:chat command, tests) there is no current conversation: nothing to publish.
 */
#[AsEventListener]
final readonly class CompactionLiveListener
{
    public function __construct(
        private CurrentConversation $current,
        private LivePublisher $live,
    ) {
    }

    public function __invoke(ConversationCompacted $event): void
    {
        $conversation = $this->current->get();
        $turnId = $this->current->turnId();
        if (!$conversation instanceof Conversation || null === $turnId || !$conversation->getId()->equals($event->conversationId)) {
            return;
        }

        // The separator may land in the thread (older messages summarized) or in the turn: refresh both.
        $this->live->refresh($conversation, LivePublisher::CONVERSATION, LivePublisher::turn($turnId));
    }
}
