<?php

declare(strict_types=1);

namespace App\Context;

/**
 * A past compaction, as shown in the thread: where it happened and what the agent kept from it.
 */
final readonly class Compaction
{
    public function __construct(
        // Number of messages in the conversation at compaction time: the separator is shown after them.
        public int $at,
        // Messages replaced by this compaction (not the running total).
        public int $summarized,
        public string $summary,
        public ?string $lastAnswer,
    ) {
    }

    /**
     * @return array{at: int, summarized: int, summary: string, last_answer: ?string}
     */
    public function toArray(): array
    {
        return ['at' => $this->at, 'summarized' => $this->summarized, 'summary' => $this->summary, 'last_answer' => $this->lastAnswer];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        if (!\is_int($data['at'] ?? null) || !\is_int($data['summarized'] ?? null) || !\is_string($data['summary'] ?? null)) {
            return null;
        }

        return new self($data['at'], $data['summarized'], $data['summary'], \is_string($data['last_answer'] ?? null) ? $data['last_answer'] : null);
    }
}
