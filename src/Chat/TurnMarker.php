<?php

declare(strict_types=1);

namespace App\Chat;

use App\Attachment\Attachment;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * The question of a worker turn carries its turn id in its metadata, so that the thread ties what belongs to a turn
 * to it on reload (TranscriptBuilder): its bubble's turn id for listening to the answer, its voice costs.
 */
final class TurnMarker
{
    public const string METADATA_KEY = 'harness_turn';

    /**
     * @param ChoiceAnswers|null $answers     the message answers the agent's ```choices blocks (ChoicesForm): kept with it
     * @param list<Attachment>   $attachments the photos and PDFs joined to it, put into each request by
     *                                        AttachmentsInputProcessor
     */
    public static function question(string $text, string $turnId, ?ChoiceAnswers $answers = null, array $attachments = []): UserMessage
    {
        $question = Message::ofUser($text);
        $question->getMetadata()->add(self::METADATA_KEY, $turnId);
        if ($answers instanceof ChoiceAnswers) {
            $question->getMetadata()->add(ChoiceAnswers::METADATA_KEY, $answers->toMetadata());
        }
        if ([] !== $attachments) {
            $question->getMetadata()->add(Attachment::METADATA_KEY, array_map(static fn (Attachment $attachment): array => $attachment->toMetadata(), $attachments));
        }

        return $question;
    }

    /**
     * The turn id of a question, null for any other message (retries, older questions, agent:chat).
     */
    public static function of(MessageInterface $message): ?string
    {
        $turnId = $message instanceof UserMessage ? $message->getMetadata()->get(self::METADATA_KEY) : null;

        return \is_string($turnId) ? $turnId : null;
    }
}
