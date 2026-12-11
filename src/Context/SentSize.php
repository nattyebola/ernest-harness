<?php

declare(strict_types=1);

namespace App\Context;

use App\Attachment\AttachmentContent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * The size of a chat call as it left: characters of its messages and tool definitions, and the fixed estimate of the
 * photos and PDFs it carried. Recorded with the call (model_call.sent_chars, attachment_tokens), next to the tokens
 * the provider counted, so that the gap between estimate and reality can be learned (TokenCalibration).
 */
final readonly class SentSize
{
    public function __construct(
        public int $chars,
        public int $attachmentTokens,
    ) {
    }

    /**
     * @param string $tools the tool definitions the call carries beside its messages (PromptOverhead::tools())
     */
    public static function of(MessageBag $sent, string $tools): self
    {
        $chars = mb_strlen($tools);
        $attachments = 0;
        foreach ($sent->getMessages() as $message) {
            $chars += mb_strlen(MessageText::of($message));
            if ($message instanceof UserMessage) {
                foreach ($message->getContent() as $part) {
                    $attachments += $part instanceof AttachmentContent ? $part->attachment->estimatedTokens() : 0;
                }
            }
        }

        return new self($chars, $attachments);
    }
}
