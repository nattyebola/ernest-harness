<?php

declare(strict_types=1);

namespace App\Context;

use App\Chat\TurnRetry;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Text representation of a message, as the model "sees" it (tool calls included). Its markers, like the labels, are for
 * the summarizer model and the size estimates, not for a human: neutral, in English.
 */
final class MessageText
{
    public static function of(MessageInterface $message): string
    {
        return match (true) {
            $message instanceof AssistantMessage => trim(($message->asText() ?? '')."\n".implode("\n", array_map(
                static fn (ToolCall $call): string => \sprintf('[call %s %s]', $call->getName(), json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)),
                $message->getToolCalls(),
            ))),
            $message instanceof ToolCallMessage => \sprintf('[result %s] %s', $message->getToolCall()->getName(), $message->asText() ?? ''),
            $message instanceof UserMessage => $message->asText() ?? '',
            $message instanceof SystemMessage => (string) $message->getContent(),
            default => '',
        };
    }

    public static function label(MessageInterface $message): string
    {
        return match (true) {
            // Labels for the summarizer model, not for a human: neutral, in English.
            // A guard's retry is a user message too: the summary must not report it as something the user asked.
            null !== TurnRetry::guardOf($message) => 'Harness check',
            $message instanceof UserMessage => 'User',
            $message instanceof AssistantMessage => 'Assistant',
            $message instanceof ToolCallMessage => 'Tool',
            default => 'System',
        };
    }
}
