<?php

declare(strict_types=1);

namespace App\Entity;

use App\Image\Photo;
use App\Repository\BankImageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The photos of a subject named in an ```image block (docs/rendering.md): those of
 * its Wikipedia article and of its Wikidata item, found by the worker at the end of a turn (App\Image\BankImages), in
 * the order the carousel shows them; none when nothing was found, so that a page never asks again. One per subject and
 * language: the same answer always shows the same photos.
 *
 * Only addresses and credits: the browser loads the photos from Wikimedia. Holds no text of a
 * user: a subject the model named, and what Wikimedia says of public images.
 */
#[ORM\Entity(repositoryClass: BankImageRepository::class, readOnly: true)]
#[ORM\Table(name: 'bank_image')]
class BankImage
{
    /** Length of a key (SHA-256, hexadecimal). */
    public const int KEY_LENGTH = 64;

    /**
     * @param list<array<mixed>> $photos Photo::toArray(), in order
     */
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', length: self::KEY_LENGTH)]
        private string $key,
        #[ORM\Column(length: 300)]
        private string $subject,
        #[ORM\Column(length: 8)]
        private string $locale,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $fetchedAt,
        /** The article the photos illustrate, as Wikipedia titles it; null when none was found. */
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $title = null,
        #[ORM\Column(type: Types::JSON)]
        private array $photos = [],
    ) {
    }

    /** The key of a subject in a language: the same subject however it is spaced or capitalised. */
    public static function keyOf(string $subject, string $locale): string
    {
        return hash('sha256', $locale."\n".mb_strtolower(trim(preg_replace('/\s+/u', ' ', $subject) ?? $subject)));
    }

    /**
     * @param list<Photo> $photos in the order the carousel shows them, at least one
     */
    public static function withPhotos(string $subject, string $locale, \DateTimeImmutable $fetchedAt, string $title, array $photos): self
    {
        return new self(self::keyOf($subject, $locale), $subject, $locale, $fetchedAt, $title, array_map(static fn (Photo $photo): array => $photo->toArray(), $photos));
    }

    public static function withoutPhotos(string $subject, string $locale, \DateTimeImmutable $fetchedAt): self
    {
        return new self(self::keyOf($subject, $locale), $subject, $locale, $fetchedAt);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getFetchedAt(): \DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function isFound(): bool
    {
        return [] !== $this->getPhotos();
    }

    /**
     * @return list<Photo>
     */
    public function getPhotos(): array
    {
        return array_values(array_filter(array_map(Photo::fromArray(...), $this->photos)));
    }
}
