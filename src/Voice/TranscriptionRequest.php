<?php

declare(strict_types=1);

namespace App\Voice;

/**
 * The text fields of a microphone request (TranscriptionController, #[MapRequestPayload]): the conversation the
 * question goes to, or, for a new conversation, the connector chosen for it. Both empty: a new conversation with the
 * account's default model.
 */
final readonly class TranscriptionRequest
{
    public function __construct(
        public string $conversation = '',
        public string $connector = '',
    ) {
    }
}
