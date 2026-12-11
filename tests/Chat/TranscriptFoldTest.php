<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\TranscriptBuilder;
use App\Chat\TranscriptEntry;
use App\Chat\Usage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The page's layout never depends on how the model works: one bubble per question, every text shown, calls grouped.
 */
final class TranscriptFoldTest extends KernelTestCase
{
    public function testEachQuestionGetsOneBubbleWithItsTextsAndGroupedCalls(): void
    {
        $call = new ToolCall('call_1', 'run_command', ['command' => 'ls']);
        $entries = [
            new TranscriptEntry(TranscriptEntry::USER, 'Question', messageId: 'u1'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, 'Je regarde.', messageId: 'a1'),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call, messageId: 'a1'),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call, messageId: 'a2'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, 'Première partie', messageId: 'a3'),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call, messageId: 'a3'),
            new TranscriptEntry(TranscriptEntry::GUARD, 'empty_answer'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, 'Seconde partie', messageId: 'a4'),
            new TranscriptEntry(TranscriptEntry::COST, '', usage: $usage = new Usage(2, 900, 40, null, 0.01, 0.013)),
            new TranscriptEntry(TranscriptEntry::USER, 'Encore', messageId: 'u2'),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call, messageId: 'a5'),
            new TranscriptEntry(TranscriptEntry::FAILURE, 'failed', messageId: 'a6'),
        ];

        $folded = self::getContainer()->get(TranscriptBuilder::class)->fold($entries);

        self::assertSame(['user', 'bubble', 'user', 'bubble'], $this->kinds($folded));
        self::assertSame($usage, $folded[1]->usage, 'The turn\'s cost goes at the foot of its bubble.');
        self::assertNull($folded[3]->usage);
        self::assertSame(['assistant', 'commands', 'assistant', 'commands', 'guard', 'assistant'], $this->kinds($folded[1]->parts));
        self::assertCount(2, $folded[1]->parts[1]->parts, 'Consecutive calls, even of two messages, are one row.');
        self::assertSame('a1', $folded[1]->parts[1]->messageId, 'Id of its first call: stable across re-renders.');
        self::assertSame(['commands', 'failure'], $this->kinds($folded[3]->parts), 'A turn stopped after a call: its failure in its bubble.');
    }

    public function testAnAnswerAGuardRefusedIsFoldedUnderItsNote(): void
    {
        $folded = self::getContainer()->get(TranscriptBuilder::class)->fold([
            new TranscriptEntry(TranscriptEntry::USER, 'On en trouve où ?', messageId: 'u1'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, "Carte avec Chine\n\n```map\nhighlight: Chine\n```", messageId: 'a1'),
            new TranscriptEntry(TranscriptEntry::GUARD, 'undrawable_maps'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, 'Carte corrigée', messageId: 'a2'),
        ]);

        $bubble = $folded[1];
        self::assertSame(['guard', 'assistant'], $this->kinds($bubble->parts), 'The rewritten answer follows the note.');
        self::assertSame(['assistant'], $this->kinds($bubble->parts[0]->parts));
        self::assertSame('a1', $bubble->parts[0]->parts[0]->messageId, 'The refused answer, kept whole under its note.');
        self::assertSame('a1', $bubble->parts[0]->messageId, 'Its id: the fold\'s HTML id, stable across re-renders.');
        self::assertSame('Carte corrigée', $bubble->markdown(), 'Neither copied…');
        self::assertSame('Carte corrigée', $bubble->spokenMarkdown(), '…nor read aloud.');
    }

    public function testABubbleCopiesTheAgentTextsAsWrittenWithoutCommandsNorNotes(): void
    {
        $call = new ToolCall('call_1', 'run_command', ['command' => 'ls']);
        $folded = self::getContainer()->get(TranscriptBuilder::class)->fold([
            new TranscriptEntry(TranscriptEntry::USER, "  Une **question**\nsur deux lignes\n"),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, "Je regarde.\n"),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call),
            new TranscriptEntry(TranscriptEntry::GUARD, 'empty_answer'),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, '  '),
            new TranscriptEntry(TranscriptEntry::ASSISTANT, "| a | b |\n|---|---|\n| 1 | 2 |"),
            new TranscriptEntry(TranscriptEntry::USER, 'Encore'),
            new TranscriptEntry(TranscriptEntry::TOOL, 'run_command', toolCall: $call),
            new TranscriptEntry(TranscriptEntry::FAILURE, 'failed'),
        ]);

        self::assertSame("Une **question**\nsur deux lignes", $folded[0]->markdown(), 'The question as typed, trimmed.');
        self::assertSame("Je regarde.\n\n| a | b |\n|---|---|\n| 1 | 2 |", $folded[1]->markdown(), 'Every text in order, a blank line between them; no command, note nor blank text.');
        self::assertSame('', $folded[3]->markdown(), 'Commands and a failure only: nothing to copy, no button.');
    }

    /**
     * @param list<TranscriptEntry> $entries
     *
     * @return list<string>
     */
    private function kinds(array $entries): array
    {
        return array_map(static fn (TranscriptEntry $entry): string => $entry->kind, $entries);
    }
}
