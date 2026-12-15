<?php

declare(strict_types=1);

namespace App\Chat;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A turn that failed after its question was stored ends with a marked assistant message.
 *
 * Without it, the history kept the question and the tool rounds already made, with no answer: the model read, on the
 * next turn, a task it seemed to have dropped. The message tells it the turn stopped; the thread shows it as the
 * failure note, which survives the next message (TurnProgress::lastFailure() only shows the note of a turn the history
 * does not close).
 */
final readonly class FailedTurn
{
    public const string METADATA_KEY = 'harness_failure';

    public function __construct(
        private MessageStoreInterface $store,
        private TranslatorInterface $translator,
        private Connection $connection,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public static function is(MessageInterface $message): bool
    {
        return null !== self::kindOf($message);
    }

    /**
     * A TurnFailure kind (FAILED, CONTEXT_FULL, a sharing limit) for a closing message, null for any other message.
     */
    public static function kindOf(MessageInterface $message): ?string
    {
        $kind = $message instanceof AssistantMessage ? $message->getMetadata()->get(self::METADATA_KEY) : null;

        return \is_string($kind) ? $kind : null;
    }

    /**
     * Appends the closing message to the conversation's history, in the owner's language.
     *
     * @param ?int   $storedBefore messages stored before the turn (TurnState::$storedBefore), null if unknown
     * @param string $kind         a TurnFailure kind: FAILED, CONTEXT_FULL or a sharing limit
     *
     * @return bool true if the history now closes the turn; false if there is nothing to close (question never
     *              stored, or the turn already has its answer) or the write failed: the caller keeps the
     *              note of TurnProgress::lastFailure() shows instead
     */
    public function close(UuidV7 $conversationId, ?int $storedBefore, string $kind, string $locale): bool
    {
        if (null === $storedBefore) {
            return false;
        }

        try {
            $bag = $this->store->load($conversationId);
            $messages = $bag->getMessages();
            $last = array_last($messages);
            if (\count($messages) <= $storedBefore || null === $last || $this->isAnswer($last)) {
                return false;
            }

            $closing = Message::ofAssistant($this->translator->trans('agent.turn_failed.'.$kind, domain: 'prompts', locale: $locale));
            $closing->getMetadata()->add(self::METADATA_KEY, $kind);
            // Apart (a savepoint inside TurnCloser's transaction): a refused write must not take the turn's end with it.
            $this->connection->transactional(fn () => $this->store->save($bag->with($closing)));

            return true;
        } catch (\Throwable $e) {
            // Never hides the turn's own failure: the note of TurnProgress::lastFailure() shows instead.
            $this->logger->error('Could not close the failed turn in the history: '.$e->getMessage());

            return false;
        }
    }

    /**
     * A text answer (not a tool round, not an empty answer): the turn failed after answering, e.g. during a retry
     * of the guards before its message was stored.
     */
    private function isAnswer(MessageInterface $message): bool
    {
        return $message instanceof AssistantMessage && !$message->hasToolCalls() && '' !== trim($message->asText() ?? '');
    }
}
