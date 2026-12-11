<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * One retry of a turn by a guard of the harness (Chat\Guard\AnswerGuard).
 *
 * The retry message is a user message marked with the guard's name: the thread shows it as a note, the metrics count
 * it, and it never counts as a question nor as a source of figures.
 */
final readonly class TurnRetry
{
    public const string METADATA_KEY = 'harness_guard';

    /**
     * @param string       $guard   the guard's name (#[AsTaggedItem], e.g. EmptyAnswer::NAME)
     * @param list<string> $details what the guard found (UngroundedAmounts: the amounts)
     */
    public function __construct(
        public string $guard,
        public array $details = [],
    ) {
    }

    /**
     * The retry message sent to the model, marked with its guard.
     */
    public function message(string $prompt): UserMessage
    {
        $message = Message::ofUser($prompt);
        $message->getMetadata()->add(self::METADATA_KEY, $this->guard);

        return $message;
    }

    /**
     * The name of the guard that sent this message, or null if it is not a guard's retry.
     */
    public static function guardOf(MessageInterface $message): ?string
    {
        $guard = $message instanceof UserMessage ? $message->getMetadata()->get(self::METADATA_KEY) : null;

        return \is_string($guard) ? $guard : null;
    }
}
