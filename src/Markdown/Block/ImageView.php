<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Entity\BankImage;

/**
 * An ```image block as the page shows it (ImageBlock): a photo of a subject (its BankImage, once the worker fetched it)
 * or an image of the workspace (its path, checked when the page renders: AnswerImagesExtension); nothing readable when
 * the block is not one (its code is then shown under a note).
 */
final readonly class ImageView
{
    /**
     * @param BankImage|null $photo the subject's photo, or the fact that none was found; null: not fetched yet
     */
    public function __construct(
        public ?string $subject = null,
        public ?string $file = null,
        public ?string $caption = null,
        public ?BankImage $photo = null,
    ) {
    }

    public function readable(): bool
    {
        return null !== $this->subject || null !== $this->file;
    }
}
