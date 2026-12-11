<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\Component\Uid\AbstractUid;

/**
 * Event: a conversation has just been compacted (automatically or via /compact).
 *
 * The compactor knows neither the displayed thread nor Mercure: a chat-side listener shows it live.
 */
final readonly class ConversationCompacted
{
    public function __construct(
        public AbstractUid $conversationId,
        public Compaction $compaction,
    ) {
    }
}
