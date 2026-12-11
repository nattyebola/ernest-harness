<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guard: empty answer, the model stopped with neither text nor tool call (qwen3 sometimes does this after long
 * thinking). First guard: the others have nothing to check in an empty answer.
 *
 * If the retry is empty too, the stored empty answer shows as a note in the thread (TranscriptBuilder).
 */
#[AsTaggedItem(self::NAME, priority: 20)]
final readonly class EmptyAnswer implements AnswerGuard
{
    public const string NAME = 'empty_answer';

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function check(GuardedTurn $turn): ?GuardRetry
    {
        if ('' !== trim($turn->text)) {
            return null;
        }

        return new GuardRetry($this->translator->trans('agent.retry.empty_answer', domain: 'prompts'));
    }

    /**
     * A stored empty answer (thread note).
     */
    public static function is(MessageInterface $message): bool
    {
        return $message instanceof AssistantMessage && !$message->hasToolCalls() && '' === trim($message->asText() ?? '');
    }
}
