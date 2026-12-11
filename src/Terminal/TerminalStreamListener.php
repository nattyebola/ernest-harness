<?php

declare(strict_types=1);

namespace App\Terminal;

use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;

/**
 * Streamed side of the terminal protocol: when the text closes a ```shell block, the run_command call is emitted right
 * after it, as if the model had called the tool. What the model writes after the block (often an output it imagines)
 * is skipped, so it stays out of the history too.
 *
 * One call per message, the first one: some models (Qwen4 Max) type the block AND emit a native tool call
 * for the same command right after it. The agent's loop runs every ToolCallComplete of a round, so both ran and the
 * command was executed twice (a line appended twice in a real run). Hence: after the block's call, the model's own
 * tool call deltas are dropped; and a native call that comes first wins, the text after it is no longer converted.
 */
final class TerminalStreamListener extends AbstractStreamListener
{
    private string $text = '';
    /** The block of this message became the call. */
    private bool $converted = false;
    /** The model emitted a tool call of its own before any block closed. */
    private bool $nativeCall = false;

    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();
        $toolDelta = $delta instanceof ToolCallStart || $delta instanceof ToolInputDelta || $delta instanceof ToolCallComplete;
        if ($this->converted) {
            if ($delta instanceof TextDelta || $toolDelta) {
                $event->skipDelta();
            }

            return;
        }
        if ($toolDelta) {
            // The model called the tool itself: its call is the message's call, nothing more is converted.
            $this->nativeCall = true;

            return;
        }
        if ($this->nativeCall || !$delta instanceof TextDelta) {
            return;
        }

        $before = \strlen($this->text);
        $this->text .= $delta->getText();
        $block = TerminalBlock::find($this->text);
        if (!$block instanceof TerminalBlock) {
            return;
        }

        $this->converted = true;
        $kept = substr($delta->getText(), 0, max(0, $block->end - $before));
        $call = new ToolCallComplete([TerminalBlockListener::call($block->command)]);
        $event->setDelta((static function () use ($kept, $delta, $call): \Generator {
            if ('' !== $kept) {
                yield new TextDelta($kept, $delta->getPhase());
            }
            yield $call;
        })());
    }
}
