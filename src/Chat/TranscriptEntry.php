<?php

declare(strict_types=1);

namespace App\Chat;

use App\Context\Compaction;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * A displayable row of the thread: user message, agent text, tool call, context compaction, or a group of them
 * (BUBBLE, COMMANDS: see TranscriptBuilder::fold()).
 */
final readonly class TranscriptEntry
{
    public const string USER = 'user';
    public const string ASSISTANT = 'assistant';
    public const string TOOL = 'tool';
    public const string COMPACTION = 'compaction';
    // Harness note: the model answered nothing (Guard\EmptyAnswer::is()).
    public const string EMPTY_ANSWER = 'empty_answer';
    // Harness note: a guard refused the answer and retried the turn; text = the guard's name (TurnRetry).
    public const string GUARD = 'guard';
    // The turn stopped without an answer (FailedTurn): text = a TurnFailure kind (FAILED, CONTEXT_FULL, or a sharing limit).
    public const string FAILURE = 'failure';
    // What the turn cost ($usage), after its last answer; fold() puts it at the foot of the turn's bubble.
    public const string COST = 'cost';
    // Everything the agent did and wrote for one question, in one bubble (TranscriptBuilder::fold()): $parts.
    public const string BUBBLE = 'bubble';
    // Consecutive tool calls inside a bubble, folded into one row (TranscriptBuilder::parts()): $parts.
    public const string COMMANDS = 'commands';

    /** The agent side of a turn: one bubble holds every such entry that follows a question (TranscriptBuilder::fold()). */
    public const array AGENT_KINDS = [self::ASSISTANT, self::TOOL, self::EMPTY_ANSWER, self::GUARD, self::FAILURE];

    public function __construct(
        public string $kind,
        public string $text,
        public ?Compaction $compaction = null,
        public ?ToolCall $toolCall = null,
        // Id of the stored message the entry comes from (symfony/ai UUID), shown in debug mode; a tool call carries
        // its assistant message's id (Ollama restarts call ids at 0, they identify nothing).
        public ?string $messageId = null,
        // COST (and the BUBBLE it is folded into): what the turn's model calls cost, tokens and dollars.
        public ?Usage $usage = null,
        /** @var list<TranscriptEntry> BUBBLE: its texts, COMMANDS and notes; COMMANDS: its TOOL entries; in order. */
        public array $parts = [],
        // USER and the BUBBLE that answers it: the worker turn's id (TurnMarker), null for an unmarked question.
        public ?string $turnId = null,
    ) {
    }

    /**
     * What a BUBBLE's 🔊 reads: its last text only, the answer after its last command,
     * without the announcements before; empty when the turn ends on a command or a note (nothing to read).
     */
    public function spokenMarkdown(): string
    {
        if (self::BUBBLE !== $this->kind) {
            return '';
        }
        $texts = [];
        foreach ($this->parts as $part) {
            if (self::ASSISTANT === $part->kind) {
                $texts[] = $part->markdown();
            } elseif (\in_array($part->kind, [self::COMMANDS, self::TOOL], true)) {
                $texts = [];
            }
        }

        return implode("\n\n", array_filter($texts, static fn (string $text): bool => '' !== $text));
    }

    /**
     * What the bubble's copy button puts in the clipboard (chat/_copy.html.twig): the Markdown as written, the user's
     * question or every text of the agent in order, joined by a blank line; the commands and the harness's notes are
     * left out. Empty: nothing to copy, no button.
     */
    public function markdown(): string
    {
        return match ($this->kind) {
            self::USER, self::ASSISTANT => trim($this->text),
            self::BUBBLE => implode("\n\n", array_filter(
                array_map(static fn (self $part): string => self::ASSISTANT === $part->kind ? $part->markdown() : '', $this->parts),
                static fn (string $text): bool => '' !== $text,
            )),
            default => '',
        };
    }
}
