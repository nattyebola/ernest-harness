<?php

declare(strict_types=1);

namespace App\Attachment;

use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * A photo or a PDF joined to a message, which the model of the conversation may see as such: the file stays in scratch/
 * and the question names it, like any attachment; its question carries this description in its metadata, and
 * AttachmentsInputProcessor puts the file itself into the request at each call, never into the stored history.
 *
 * The SHA-256 is the file as it was sent: a file the model or the user changed since is never sent again (the request
 * would no longer be the one in the provider's cache either).
 */
final readonly class Attachment
{
    public const string METADATA_KEY = 'harness_attachments';

    public const string IMAGE = 'image';
    public const string PDF = 'pdf';

    /** Media types sent as images: what the providers read, and what PhotoReducer re-encodes. */
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    public const string PDF_TYPE = 'application/pdf';

    /** The latest files of a conversation sent again at each call. */
    public const int MAX_SENT = 4;

    /** A longer PDF is only named, like any other file: the model reads it with pdftotext. */
    public const int MAX_PDF_PAGES = 20;

    /**
     * Estimates for the context gauge and the compaction threshold: about what Claude counts for a photo reduced to
     * 1,600 px, and for a PDF page (its text plus its picture).
     */
    public const int IMAGE_TOKENS = 1600;
    public const int PDF_PAGE_TOKENS = 2000;

    /**
     * @param string   $path      as the model sees it ("scratch/cours.jpg")
     * @param string   $mediaType read from the content
     * @param int|null $pages     a PDF's page count, null when unknown (then it is only named)
     */
    public function __construct(
        public string $path,
        public string $mediaType,
        public string $sha256,
        public ?int $pages = null,
    ) {
    }

    /**
     * IMAGE, PDF, or null for any other file (only named).
     */
    public static function kindOf(string $mediaType): ?string
    {
        return match (true) {
            \in_array($mediaType, self::IMAGE_TYPES, true) => self::IMAGE,
            self::PDF_TYPE === $mediaType => self::PDF,
            default => null,
        };
    }

    public function kind(): string
    {
        return self::kindOf($this->mediaType) ?? throw new \LogicException('Not an attachment type: '.$this->mediaType);
    }

    /**
     * Whether it may be sent at all, whatever the model: a PDF of known length within the limit.
     */
    public function sendable(): bool
    {
        return self::IMAGE === $this->kind() || (null !== $this->pages && $this->pages >= 1 && $this->pages <= self::MAX_PDF_PAGES);
    }

    public function estimatedTokens(): int
    {
        return self::IMAGE === $this->kind() ? self::IMAGE_TOKENS : ($this->pages ?? 0) * self::PDF_PAGE_TOKENS;
    }

    /**
     * @return array{path: string, type: string, sha256: string, pages: int|null}
     */
    public function toMetadata(): array
    {
        return ['path' => $this->path, 'type' => $this->mediaType, 'sha256' => $this->sha256, 'pages' => $this->pages];
    }

    /**
     * The attachments a message carries, in the order they were joined; none for any other message or an entry that
     * does not have the expected shape.
     *
     * @return list<self>
     */
    public static function of(MessageInterface $message): array
    {
        $entries = $message instanceof UserMessage ? $message->getMetadata()->get(self::METADATA_KEY) : null;
        if (!\is_array($entries)) {
            return [];
        }

        $attachments = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry) || !\is_string($entry['path'] ?? null) || !\is_string($entry['type'] ?? null) || !\is_string($entry['sha256'] ?? null)
                || null === self::kindOf($entry['type'])) {
                continue;
            }
            $pages = $entry['pages'] ?? null;
            $attachments[] = new self($entry['path'], $entry['type'], $entry['sha256'], \is_int($pages) ? $pages : null);
        }

        return $attachments;
    }

    /**
     * The attachments sent again at a call: the latest MAX_SENT sendable ones of the conversation, keyed by the
     * position of their message, in the conversation's order. What the model can read is decided by the caller.
     *
     * @param list<MessageInterface> $messages
     * @param \Closure(self): bool   $readable
     *
     * @return array<int, list<self>> message position => its attachments sent
     */
    public static function latest(array $messages, \Closure $readable): array
    {
        $kept = [];
        $count = 0;
        for ($position = \count($messages) - 1; $position >= 0 && $count < self::MAX_SENT; --$position) {
            $attachments = self::of($messages[$position]);
            for ($index = \count($attachments) - 1; $index >= 0 && $count < self::MAX_SENT; --$index) {
                $attachment = $attachments[$index];
                if ($attachment->sendable() && $readable($attachment)) {
                    // Newest first while looking; put back in order below.
                    $kept[$position] = [$attachment, ...$kept[$position] ?? []];
                    ++$count;
                }
            }
        }
        ksort($kept);

        return $kept;
    }
}
