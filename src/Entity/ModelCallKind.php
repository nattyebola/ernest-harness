<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * What a paid model call did (ModelCall::$kind): a chat completion (agent rounds, compaction, console), an answer read
 * aloud (speech connector) or a question spoken into the microphone (transcription connector).
 */
enum ModelCallKind: string
{
    case Chat = 'chat';
    case Speech = 'speech';
    case Transcription = 'transcription';

    /**
     * A voice call: never in a turn's token budget, only in the account's share.
     */
    public function isVoice(): bool
    {
        return self::Chat !== $this;
    }
}
