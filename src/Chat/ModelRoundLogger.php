<?php

declare(strict_types=1);

namespace App\Chat;

use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * One log line per model call: finish reason, tokens, thinking and text sizes, tools.
 *
 * Read from the stored history: each assistant answer carries the metadata of its own call.
 * This is what tells apart, after the fact, "thinking only, then stop" (stop) from a cut-off (length).
 */
final readonly class ModelRoundLogger
{
    public function __construct(
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int $from number of messages stored before the turn: only the following ones are logged
     */
    public function log(MessageBag $stored, int $from): void
    {
        foreach (\array_slice($stored->getMessages(), $from) as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }
            $metadata = $message->getMetadata();
            $finish = $metadata->get('finish_reason');
            $usage = $metadata->get('token_usage');
            $thinking = array_sum(array_map(static fn (Thinking $t): int => mb_strlen($t->getContent()), $message->getThinking()));

            $this->logger->info(\sprintf(
                'Model call: finish %s, %s tokens generated, thinking %d chars, text %d chars, tools: %s',
                $finish instanceof FinishReason ? $finish->getRaw() : '?',
                $usage instanceof TokenUsage ? (string) ($usage->getCompletionTokens() ?? '?') : '?',
                $thinking,
                mb_strlen(trim($message->asText() ?? '')),
                implode(', ', array_map(static fn (ToolCall $call): string => $call->getName(), $message->getToolCalls())) ?: 'none',
            ));
        }
    }
}
