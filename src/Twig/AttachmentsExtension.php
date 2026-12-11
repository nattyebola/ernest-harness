<?php

declare(strict_types=1);

namespace App\Twig;

use App\Attachment\ReadableKinds;
use Twig\Attribute\AsTwigFunction;

/**
 * What the composer's chips say of a chosen file (chat/_message_form.html.twig, attachments_controller.js): whether
 * the conversation's model will see it as such, a photo or a PDF.
 */
final readonly class AttachmentsExtension
{
    public function __construct(
        private ReadableKinds $kinds,
    ) {
    }

    /**
     * @return list<string> Attachment::IMAGE, Attachment::PDF
     */
    #[AsTwigFunction('attachment_kinds')]
    public function kinds(?string $connector): array
    {
        return $this->kinds->ofConnector($connector);
    }
}
