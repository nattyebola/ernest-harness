<?php

declare(strict_types=1);

namespace App\Image;

/**
 * What WikipediaImages found for a subject: its article, and its photos in the order the carousel shows them.
 */
final readonly class SubjectPhotos
{
    /**
     * @param list<Photo> $photos at least one
     */
    public function __construct(
        public string $title,
        public array $photos,
    ) {
    }
}
