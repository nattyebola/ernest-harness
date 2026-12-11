<?php

declare(strict_types=1);

namespace App\Terminal;

use App\Tool\RunCommand;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\String\ByteString;

/**
 * Terminal protocol, hybrid with the toolbox: a ```shell block in the model's text becomes a real run_command call,
 * so the agent's loop runs it through the toolbox like any other call (tracer, live display, eviction, history). The
 * model types its command as in a terminal; no JSON string to escape.
 *
 * Read whole (agent:chat): the text is cut after the block, and the call is added to the result.
 * Streamed (worker): a stream listener adds the call when the block closes (TerminalStreamListener).
 *
 * The only way the model runs commands: it types them, as in a terminal. Only for
 * calls that offer run_command (a summary request has no tools).
 */
#[AsEventListener]
final readonly class TerminalBlockListener
{
    public function __invoke(ResultConvertedEvent $event): void
    {
        if (!$this->offersRunCommand($event->getOptions())) {
            return;
        }

        $result = $event->getResult();
        if ($result instanceof StreamResult) {
            $result->addListener(new TerminalStreamListener());

            return;
        }

        $converted = $this->convert($result);
        if ($converted instanceof ResultInterface) {
            $converted->getMetadata()->merge($result->getMetadata());
            if ($result->getRawResult() instanceof \Symfony\AI\Platform\Result\RawResultInterface) {
                $converted->setRawResult($result->getRawResult());
            }
            $event->setResult($converted);
        }
    }

    public static function call(string $command): ToolCall
    {
        // Own id: Ollama's ids restart at 0 in every response, nothing relies on them (LivePublisher).
        return new ToolCall('terminal-'.ByteString::fromRandom(8, '0123456789abcdef')->toString(), RunCommand::NAME, ['command' => $command]);
    }

    /**
     * Text with a command block → the text up to the block, then the call. Anything else is left as it is: an answer
     * with no block, or a result that already calls a tool (the model may still use JSON calls).
     */
    private function convert(ResultInterface $result): ?ResultInterface
    {
        if ($result instanceof TextResult) {
            $block = TerminalBlock::find($result->getContent());

            return $block instanceof TerminalBlock ? new MultiPartResult([
                new TextResult(substr($result->getContent(), 0, $block->end), $result->getSignature(), $result->getPhase()),
                new ToolCallResult([self::call($block->command)]),
            ]) : null;
        }
        if (!$result instanceof MultiPartResult || $result->asToolCallResult() instanceof ToolCallResult) {
            return null;
        }

        $parts = [];
        $found = false;
        foreach ($result->getContent() as $part) {
            $block = !$found && $part instanceof TextResult ? TerminalBlock::find($part->getContent()) : null;
            if (!$block instanceof TerminalBlock) {
                $parts[] = $part;
                continue;
            }
            $found = true;
            $parts[] = new TextResult(substr($part->getContent(), 0, $block->end), $part->getSignature(), $part->getPhase());
            $parts[] = new ToolCallResult([self::call($block->command)]);
        }

        return $found ? new MultiPartResult($parts) : null;
    }

    /**
     * The tools option as the agent passes it (Tool objects or names), or as the platform has already turned it into
     * the provider's format by the time the result is converted (["type" => "function", "function" => ["name" => …]]).
     *
     * @param array<mixed> $options
     */
    private function offersRunCommand(array $options): bool
    {
        foreach (\is_array($options['tools'] ?? null) ? $options['tools'] : [] as $tool) {
            $name = match (true) {
                $tool instanceof Tool => $tool->getName(),
                \is_array($tool) && \is_array($tool['function'] ?? null) => $tool['function']['name'] ?? null,
                \is_array($tool) => $tool['name'] ?? null,
                default => $tool,
            };
            if (RunCommand::NAME === $name) {
                return true;
            }
        }

        return false;
    }
}
