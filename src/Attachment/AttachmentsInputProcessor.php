<?php

declare(strict_types=1);

namespace App\Attachment;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Puts the photos and PDFs joined to the conversation's questions into the request, when the model reads them: the
 * latest Attachment::MAX_SENT ones, each right after its question's text, the latest
 * one with a cache point (AttachmentNormalizer). A copy for this call only, like the other context processors: the
 * stored history keeps the text and the description.
 *
 * Priority −55: after the summary (−50, so that only the messages it leaves are looked at), before the context
 * appended to the last question (−60 to −62), which comes after the attachments: the question's prefix, its files
 * included, stays the same from one turn to the next.
 *
 * OpenRouter only: the local models read no image today (a model that does not read them only gets the file's
 * name).
 */
#[AsInputProcessor(agent: 'ai.agent.open_router', priority: -55)]
final readonly class AttachmentsInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private Attachments $attachments,
        private ReadableKinds $kinds,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $messages = $bag->getMessages();
        $sent = $this->attachments->latestSent($messages, $this->kinds->ofModel($input->getModel()));
        if ([] === $sent) {
            return;
        }

        $last = array_key_last($sent);
        foreach ($sent as $position => $attachments) {
            $question = $messages[$position];
            \assert($question instanceof UserMessage);
            $parts = [];
            foreach ($attachments as $index => $part) {
                $cachePoint = $position === $last && $index === array_key_last($attachments);
                $parts[] = $cachePoint ? new AttachmentContent($part->attachment, $part->bytes, cachePoint: true) : $part;
            }
            $copy = Message::ofUser(...[...$question->getContent(), ...$parts]);
            // The question stays recognisable (turn id, answers, attachments) to the processors after this one.
            $copy->getMetadata()->set($question->getMetadata()->all());
            $bag = $bag->replace($question->getId(), $copy);
        }
        $input->setMessageBag($bag);
    }
}
