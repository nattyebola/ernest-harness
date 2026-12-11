<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Frees up the window mid-turn: the oldest tool results are replaced by a one-line reminder.
 *
 * Complements compaction, which only happens at the start of a turn and always keeps the last two turns whole:
 * a single 44 KB grep was enough to fill qwen3's 16k tokens. Deterministic, with no model call.
 * Only the copy sent to the model changes: the stored history keeps the full results.
 * The results of the last round of calls are never evicted: the model is using them.
 */
final readonly class ToolResultEviction
{
    public function __construct(
        private TokenEstimator $estimator,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<MessageInterface> $messages
     * @param list<string>           $readable the attachment kinds the model reads (TokenEstimator::estimate())
     *
     * @return list<MessageInterface> the same messages, or a copy where old tool results are evicted
     */
    public function fit(array $messages, int $limit, string $extra = '', array $readable = [], Calibration $calibration = new Calibration()): array
    {
        $ratio = $calibration->charsPerToken;
        $tokens = $this->estimator->estimate($messages, $extra, $readable, $ratio) + $calibration->correction;
        if ($tokens <= $limit) {
            return $messages;
        }

        // Last round: the results following the last assistant message that calls tools.
        $lastRound = 0;
        foreach ($messages as $i => $message) {
            if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
                $lastRound = $i;
            }
        }

        foreach ($messages as $i => $message) {
            if ($tokens <= $limit || $i >= $lastRound) {
                break;
            }
            if (!$message instanceof ToolCallMessage) {
                continue;
            }
            $evicted = Message::ofToolCall($message->getToolCall(), $this->placeholder($message));
            $tokens -= $this->estimator->estimate([$message], '', [], $ratio) - $this->estimator->estimate([$evicted], '', [], $ratio);
            $messages[$i] = $evicted;
        }

        return $messages;
    }

    /**
     * @param list<string> $readable the attachment kinds the model reads (TokenEstimator::estimate())
     * @param string       $extra    what the call sends outside the messages (the tool definitions)
     */
    public function fitBag(MessageBag $bag, int $limit, array $readable = [], string $extra = '', Calibration $calibration = new Calibration()): MessageBag
    {
        $messages = $bag->getMessages();
        $fitted = $this->fit($messages, $limit, $extra, $readable, $calibration);
        if ($fitted === $messages) {
            return $bag;
        }

        $copy = MessageBag::forId($bag->getId(), ...$fitted);
        $copy->getMetadata()->set($bag->getMetadata()->all());

        return $copy;
    }

    private function placeholder(ToolCallMessage $message): string
    {
        $call = $message->getToolCall();

        return $this->translator->trans('context.evicted', [
            'tool' => $call->getName(),
            'arguments' => mb_strimwidth((string) json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 200, '…'),
            'chars' => mb_strlen($message->asText() ?? ''),
        ], 'prompts');
    }
}
