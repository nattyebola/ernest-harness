<?php

declare(strict_types=1);

namespace App\Voice;

/**
 * A question spoken into the microphone, as text; $call: its ModelCall row (null when it was not recorded), which the
 * text, once sent, brings to its turn.
 */
final readonly class Transcription
{
    public function __construct(
        public string $text,
        public ?int $call,
    ) {
    }
}
