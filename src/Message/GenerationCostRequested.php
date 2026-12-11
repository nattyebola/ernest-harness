<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Read OpenRouter's exact cost of a call and correct its ModelCall row, which holds an estimate until then
 * (GenerationCostHandler, GET /api/v1/generation, which answers 404 until OpenRouter has the figures):
 *  - a speech call: OpenRouter knows its cost only minutes after the call;
 *  - a streamed chat call: its row is written at its first chunk with a cost of 0,
 *    and its last chunk brings the exact cost; a stream cut before that ("Stop", an error) never gets it otherwise.
 * Sent with a delay, sent again while the figures are not there yet.
 */
#[AsMessage('async')]
final readonly class GenerationCostRequested
{
    /** Two minutes between two readings: a speech generation appears after 1 to 3 minutes. */
    public const int DELAY_MS = 120_000;

    /**
     * Before the first reading of a chat call: a stream lasts seconds to a minute, and OpenRouter has a chat generation's
     * figures a few seconds after it ends. A completed stream has its cost by then: the reading does nothing.
     */
    public const int CHAT_DELAY_MS = 90_000;

    /** Readings at most (30 minutes): after them, the estimate stays and a warning is logged. */
    public const int MAX_ATTEMPTS = 15;

    public function __construct(
        public int $modelCallId,
        public string $generation,
        public int $attempt = 1,
    ) {
    }
}
