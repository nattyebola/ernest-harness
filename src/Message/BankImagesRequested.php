<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Look up again the photos of ```image subjects a turn could not get: Wikimedia refused or did not answer,
 * or the answer named more than BankImages::MAX_PER_TURN subjects. Sent with a delay by BankImages, handled by
 * BankImagesHandler, which shows the photos found on the conversation's page; sent again, each time later, while some
 * are still missing.
 */
// After the chat's turns: a lookup may wait minutes for Wikimedia's rate limit.
#[AsMessage('background')]
final readonly class BankImagesRequested
{
    /** One minute before the first lookup, two before the second, and so on: 15 minutes in all. */
    public const int DELAY_MS = 60_000;

    /** Lookups at most: after them, the photos stay "not available yet" until a turn names their subject again. */
    public const int MAX_ATTEMPTS = 5;

    /**
     * @param list<string> $subjects as the blocks name them
     */
    public function __construct(
        public string $conversationId,
        public string $locale,
        public array $subjects,
        public int $attempt = 1,
    ) {
    }

    public function delayMs(): int
    {
        return self::DELAY_MS * $this->attempt;
    }
}
