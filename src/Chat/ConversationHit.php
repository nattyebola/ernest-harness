<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * A conversation found by ConversationSearch: its title, and the message where the words were found with an excerpt
 * of it (none when the words are only in the title, or spread over several messages).
 */
final readonly class ConversationHit
{
    public function __construct(
        public string $conversationId,
        public string $title,
        public \DateTimeImmutable $updatedAt,
        public ?string $messageId,
        private ?string $excerpt,
    ) {
    }

    /**
     * The excerpt cut where the words were found, for the template to mark them without trusting the text as HTML.
     *
     * @return list<array{text: string, marked: bool}>
     */
    public function excerptParts(): array
    {
        if (null === $this->excerpt) {
            return [];
        }
        // Text written by the model or the user: preg_*, never u() (ConversationSearch::MARK_*). Markdown's emphasis and
        // inline code marks are dropped: the excerpt is read as plain text.
        $excerpt = preg_replace('/\*\*|__|`/u', '', $this->excerpt) ?? $this->excerpt;
        $pieces = preg_split('/('.ConversationSearch::MARK_START.'.*?'.ConversationSearch::MARK_END.')/us', $excerpt, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);
        $parts = [];
        foreach (false === $pieces ? [$excerpt] : $pieces as $piece) {
            $marked = str_starts_with($piece, ConversationSearch::MARK_START);
            $parts[] = [
                'text' => $marked ? str_replace([ConversationSearch::MARK_START, ConversationSearch::MARK_END], '', $piece) : $piece,
                'marked' => $marked,
            ];
        }

        return $parts;
    }
}
