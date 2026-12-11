<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * What a turn produced, read by its caller instead of parsing what it displays (evals).
 */
final readonly class TurnResult
{
    /**
     * @param string          $text       every text of the turn's last agent call, in order (what the page shows)
     * @param string          $answer     the text of its last model call (the final answer)
     * @param list<TurnRetry> $retries    the retries by the harness's guards, in order
     * @param int             $toolCalls  tool calls of the whole turn, retries included
     * @param Usage|null      $usage      tokens and cost of the turn's model calls; null when none reported any
     * @param string          $outcome    TurnOutcome::ANSWERED or EMPTY (a failed turn throws instead)
     * @param int             $durationMs from the start of the turn to its result, retries included
     */
    public function __construct(
        public string $text,
        public string $answer,
        public array $retries,
        public int $toolCalls,
        public ?Usage $usage,
        public string $outcome,
        public int $durationMs,
    ) {
    }
}
