<?php

declare(strict_types=1);

namespace App\Chat;

use App\Chat\Guard\EmptyAnswer;
use App\Context\Compaction;
use App\Context\ConversationCompactor;
use App\Entity\Conversation;
use App\OpenRouter\OpenRouterBilling;
use App\Repository\ModelCallRepository;
use App\Terminal\TerminalBlock;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Rebuilds the displayed thread from the full MessageStore history (summaries included: nothing is lost),
 * with a separator at each compaction, where it happened.
 */
final readonly class TranscriptBuilder
{
    public function __construct(
        private MessageStoreInterface $store,
        private ConversationCompactor $compactor,
        private OpenRouterBilling $billing,
        private ModelCallRepository $calls,
    ) {
    }

    /**
     * Entries of the stored messages whose index is in [$from, $until): the thread is [0, start of the running
     * turn), each running turn is [its start, …) (TurnState::$storedBefore).
     *
     * @return list<TranscriptEntry>
     */
    public function build(Conversation $conversation, int $from = 0, ?int $until = null): array
    {
        $bag = $this->store->load($conversation->getId());
        $compactions = $this->compactor->history($bag);
        $turnUsages = $this->turnUsages($bag->getMessages(), $this->voiceUsages($conversation));
        $kept = [];
        $position = 0;
        foreach ($bag->getMessages() as $index => $message) {
            // Same count as the compactor (system message excluded): a compaction is shown after its "at" messages.
            if ($message instanceof SystemMessage) {
                continue;
            }
            $entries = $this->compactionsAt($compactions, $position);
            ++$position;
            $messageId = $message->getId()->toRfc4122();

            if (null !== ($guard = TurnRetry::guardOf($message))) {
                $entries[] = new TranscriptEntry(TranscriptEntry::GUARD, $guard);
            } elseif ($message instanceof UserMessage) {
                $entries[] = new TranscriptEntry(TranscriptEntry::USER, $message->asText() ?? '', messageId: $messageId, turnId: TurnMarker::of($message));
            } elseif (null !== ($failure = FailedTurn::kindOf($message))) {
                $entries[] = new TranscriptEntry(TranscriptEntry::FAILURE, $failure, messageId: $messageId);
            } elseif (EmptyAnswer::is($message)) {
                $entries[] = new TranscriptEntry(TranscriptEntry::EMPTY_ANSWER, '');
            } elseif ($message instanceof AssistantMessage) {
                $text = trim($message->asText() ?? '');
                $toolCalls = $message->getToolCalls();
                // Its text first (written before its calls), whatever it is: the page never guesses whether a text
                // is an answer or an announcement, that depends on how the model works. Without the ```shell block
                // that became the call: the tool row shows the command.
                $shown = [] === $toolCalls ? $text : $this->withoutCommandBlock($text);
                if ('' !== $shown) {
                    $entries[] = new TranscriptEntry(TranscriptEntry::ASSISTANT, $shown, messageId: $messageId);
                }
                foreach ($toolCalls as $toolCall) {
                    $entries[] = new TranscriptEntry(TranscriptEntry::TOOL, $toolCall->getName(), toolCall: $toolCall, messageId: $messageId);
                }
                if (isset($turnUsages[$index])) {
                    $entries[] = new TranscriptEntry(TranscriptEntry::COST, '', usage: $turnUsages[$index]);
                }
            }
            // ToolCallMessage: the raw result is not shown in the thread, the call is enough to follow what the agent did.

            if ($index >= $from && (null === $until || $index < $until)) {
                array_push($kept, ...$entries);
            }
        }

        // A compaction made at the last message (or beyond, if the history changed) closes the last range.
        if (null === $until) {
            array_push($kept, ...array_map(
                static fn (Compaction $c): TranscriptEntry => new TranscriptEntry(TranscriptEntry::COMPACTION, $c->summary, compaction: $c),
                array_filter($compactions, static fn (Compaction $c): bool => $c->at >= $position),
            ));
        }

        return $kept;
    }

    /**
     * The thread as the page shows it, whatever the model: after each question, ONE bubble with everything the agent
     * wrote and did, in order (its texts, its tool calls grouped by parts(), the harness's notes, a failure). No text
     * is told apart from another by the model's habits: an answer split around a command (a command typed mid-answer)
     * reads as one. Only an answer a guard refused is folded, under the guard's note (parts()). A turn's cost goes at
     * the foot of its bubble; compactions stay between bubbles.
     *
     * @param list<TranscriptEntry> $entries
     *
     * @return list<TranscriptEntry>
     */
    public function fold(array $entries): array
    {
        $folded = [];
        $bubble = [];
        // The question's turn, which its bubble answers (the 🔊 reads it by this id).
        $turn = null;
        // null: one more pass to close the last bubble.
        foreach ([...$entries, null] as $entry) {
            if ($entry instanceof TranscriptEntry && \in_array($entry->kind, TranscriptEntry::AGENT_KINDS, true)) {
                $bubble[] = $entry;
                continue;
            }
            if ([] !== $bubble) {
                // The turn's cost right after its bubble goes at its foot (its "$"), not on a line of its own.
                $cost = $entry instanceof TranscriptEntry && TranscriptEntry::COST === $entry->kind ? $entry : null;
                $folded[] = new TranscriptEntry(TranscriptEntry::BUBBLE, '', messageId: $this->firstId($bubble), usage: $cost?->usage, parts: $this->parts($bubble), turnId: $turn);
                $bubble = [];
                if ($cost instanceof TranscriptEntry) {
                    continue;
                }
            }
            if ($entry instanceof TranscriptEntry) {
                $folded[] = $entry;
                $turn = TranscriptEntry::USER === $entry->kind ? $entry->turnId : $turn;
            }
        }

        return $folded;
    }

    /**
     * The entries of a bubble, each run of consecutive tool calls folded into one COMMANDS row ("3 commands"), and
     * each answer a guard refused folded into the GUARD note that follows it (the rewritten
     * answer follows, the first one stays readable but closed; neither copied nor read aloud).
     *
     * @param list<TranscriptEntry> $entries
     *
     * @return list<TranscriptEntry>
     */
    public function parts(array $entries): array
    {
        $parts = [];
        $calls = [];
        foreach ([...$entries, null] as $entry) {
            if ($entry instanceof TranscriptEntry && TranscriptEntry::TOOL === $entry->kind) {
                $calls[] = $entry;
                continue;
            }
            if ([] !== $calls) {
                // Id of its first call's message: the row's HTML id, stable across re-renders (Live keeps it open).
                $parts[] = new TranscriptEntry(TranscriptEntry::COMMANDS, '', messageId: $this->firstId($calls), parts: $calls);
                $calls = [];
            }
            // A guard checks the final answer, the text right before its note (an empty one is a note of its own).
            $refused = end($parts);
            if ($entry instanceof TranscriptEntry && TranscriptEntry::GUARD === $entry->kind && false !== $refused && TranscriptEntry::ASSISTANT === $refused->kind) {
                array_pop($parts);
                $parts[] = new TranscriptEntry(TranscriptEntry::GUARD, $entry->text, messageId: $refused->messageId, parts: [$refused]);
                continue;
            }
            if ($entry instanceof TranscriptEntry) {
                $parts[] = $entry;
            }
        }

        return $parts;
    }

    /**
     * @param list<TranscriptEntry> $entries
     */
    private function firstId(array $entries): ?string
    {
        return array_find($entries, static fn (TranscriptEntry $entry): bool => null !== $entry->messageId)?->messageId;
    }

    /**
     * The text of a message without the ```shell block that became its call (TerminalBlockListener): the command is
     * already shown by the tool row. The stored text ends with that block; a block elsewhere stays.
     */
    private function withoutCommandBlock(string $text): string
    {
        $block = TerminalBlock::find($text);

        return $block instanceof TerminalBlock && '' === trim(substr($text, $block->end))
            ? rtrim(substr($text, 0, $block->start))
            : $text;
    }

    /**
     * What each turn cost (tokens and dollars of its model calls), keyed by the index of its last assistant message
     * (where it is shown). A turn starts at a user message; the harness's own retries (TurnRetry)
     * stay in the turn they retry. A running turn shows what it cost so far. A turn whose calls reported nothing has none.
     * Its voice adds to it: the question spoken into the microphone and the answer read
     * aloud, under the bubble.
     *
     * @param array<int, MessageInterface> $messages
     * @param array<string, Usage>         $voice    what each turn's voice cost, by turn id
     *
     * @return array<int, Usage>
     */
    private function turnUsages(array $messages, array $voice): array
    {
        $usages = [];
        $sum = null;
        $last = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof UserMessage && null === TurnRetry::guardOf($message)) {
                if (null !== $last && $sum instanceof Usage) {
                    $usages[$last] = $sum;
                }
                $turn = TurnMarker::of($message);
                $sum = null === $turn ? null : $voice[$turn] ?? null;
                $last = null;
            } elseif ($message instanceof AssistantMessage) {
                $usage = Usage::of($message, $this->billing);
                if ($usage instanceof Usage) {
                    $sum = $sum?->plus($usage) ?? $usage;
                }
                $last = $index;
            }
        }
        if (null !== $last && $sum instanceof Usage) {
            $usages[$last] = $sum;
        }

        return $usages;
    }

    /**
     * What each turn's voice cost (its question spoken, its answer read aloud): equivalent tokens (VoiceTokens) and dollars.
     *
     * @return array<string, Usage> by turn id
     */
    private function voiceUsages(Conversation $conversation): array
    {
        return array_map(
            fn (array $turn): Usage => new Usage($turn['calls'], $turn['prompt'], $turn['completion'], null, $turn['cost'], $this->billing->real($turn['cost'])),
            $this->calls->voiceOf($conversation->getId()),
        );
    }

    /**
     * @param list<Compaction> $compactions
     *
     * @return list<TranscriptEntry>
     */
    private function compactionsAt(array $compactions, int $position): array
    {
        return array_values(array_map(
            static fn (Compaction $c): TranscriptEntry => new TranscriptEntry(TranscriptEntry::COMPACTION, $c->summary, compaction: $c),
            array_filter($compactions, static fn (Compaction $c): bool => $c->at === $position),
        ));
    }
}
