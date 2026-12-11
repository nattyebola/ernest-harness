<?php

declare(strict_types=1);

namespace App\Attachment;

use Symfony\AI\Platform\Message\Content\ContentInterface;

/**
 * An attachment put into a request (AttachmentsInputProcessor), sent by AttachmentNormalizer: never stored, the
 * history keeps the question's text and its Attachment metadata only.
 *
 * Not symfony/ai's Image or Document: OpenRouter's contract has no normalizer for a Document, and neither lets a
 * cache point be set on one content block.
 */
final readonly class AttachmentContent implements ContentInterface
{
    /**
     * @param bool $cachePoint the latest attachment of the request: its prefix is read back from the cache by the
     *                         next turns
     */
    public function __construct(
        public Attachment $attachment,
        public string $bytes,
        public bool $cachePoint = false,
    ) {
    }

    public function dataUrl(): string
    {
        return \sprintf('data:%s;base64,%s', $this->attachment->mediaType, base64_encode($this->bytes));
    }

    public function fileName(): string
    {
        return basename($this->attachment->path);
    }
}
