<?php

declare(strict_types=1);

namespace App\Context;

use App\Attachment\Attachment;
use Symfony\AI\Platform\Message\MessageInterface;

/**
 * Rough estimate of the token count, since symfony/ai has no counter.
 *
 * 3.5 characters per token unless the model's own ratio is known (TokenCalibration, learned from the provider's
 * counts: a model may read ~2.2 of French texts); the exact figure is only known after the call.
 * The photos and PDFs sent again with the questions count at a fixed estimate each (Attachment::estimatedTokens()),
 * only those of the kinds the model reads (a model that does not read them only gets their names): whether the file
 * is still the one sent is not checked, an estimate that never undercounts.
 */
final readonly class TokenEstimator
{
    public const float CHARS_PER_TOKEN = 3.5;

    /**
     * @param iterable<MessageInterface> $messages
     * @param list<string>               $readable the attachment kinds the model reads (ReadableKinds::ofCalledModel())
     */
    public function estimate(iterable $messages, string $extra = '', array $readable = [], float $charsPerToken = self::CHARS_PER_TOKEN): int
    {
        $messages = \is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $chars = mb_strlen($extra);
        foreach ($messages as $message) {
            $chars += mb_strlen(MessageText::of($message));
        }
        $attachments = 0;
        foreach (Attachment::latest($messages, static fn (Attachment $attachment): bool => \in_array($attachment->kind(), $readable, true)) as $sent) {
            foreach ($sent as $attachment) {
                $attachments += $attachment->estimatedTokens();
            }
        }

        return (int) ceil($chars / $charsPerToken) + $attachments;
    }
}
