<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Markdown\TextSegments;
use App\Model\ModelAvailability;

/**
 * Which questions of the agent (```choices blocks) still wait for an answer: those of the
 * last text of the thread's last bubble, when no turn is running and the conversation's model can answer. Any other
 * is shown frozen: answered, or passed over by a message typed in the composer.
 */
final readonly class OpenChoices
{
    public function __construct(
        private TranscriptBuilder $transcript,
        private TurnProgress $progress,
        private ModelAvailability $availability,
        private TextSegments $segments,
    ) {
    }

    /**
     * Id of the stored message whose questions wait for an answer, if any (checked again by ChoicesForm before sending).
     */
    public function of(Conversation $conversation): ?string
    {
        if ([] !== $this->progress->active($conversation->getId())
            || !$this->availability->isAvailableFor($conversation->getOwner(), $conversation->getConnector())) {
            return null;
        }

        return $this->inThread($this->transcript->fold($this->transcript->build($conversation)));
    }

    /**
     * The same in a thread already built (ConversationView, whose own checks come first): the last text of the last
     * bubble, if nothing was asked after it and it holds choices.
     *
     * @param list<TranscriptEntry> $entries folded (TranscriptBuilder::fold())
     */
    public function inThread(array $entries): ?string
    {
        $last = array_find(array_reverse($entries), static fn (TranscriptEntry $entry): bool => \in_array($entry->kind, [TranscriptEntry::USER, TranscriptEntry::BUBBLE], true));
        if (!$last instanceof TranscriptEntry || TranscriptEntry::BUBBLE !== $last->kind) {
            return null;
        }
        $text = $last->parts[array_key_last($last->parts) ?? -1] ?? null;
        if (!$text instanceof TranscriptEntry || TranscriptEntry::ASSISTANT !== $text->kind || null === $text->messageId) {
            return null;
        }

        return $this->segments->apply($text->text) && [] !== $this->segments->questions($text->text) ? $text->messageId : null;
    }
}
