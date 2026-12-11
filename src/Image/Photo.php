<?php

declare(strict_types=1);

namespace App\Image;

/**
 * One photo of a subject (WikipediaImages): its thumbnail at upload.wikimedia.org, which the browser loads directly
 * (Wikimedia is trusted for showing photos), and the credits shown under it.
 */
final readonly class Photo
{
    public function __construct(
        /** Its thumbnail at https://upload.wikimedia.org/. */
        public string $url,
        public int $width,
        public int $height,
        /** Plain text, null when Wikimedia does not say. */
        public ?string $artist,
        /** As Wikimedia writes it: "CC BY-SA 4.0", "Public domain". */
        public string $licence,
        /** The file's page: author, licence and the original. */
        public string $source,
        /** A Featured picture or a Quality image of Commons. */
        public bool $assessed = false,
    ) {
    }

    /**
     * @param array<mixed> $data as toArray() wrote it
     */
    public static function fromArray(array $data): ?self
    {
        $url = $data['url'] ?? null;
        $width = $data['width'] ?? null;
        $height = $data['height'] ?? null;
        $artist = $data['artist'] ?? null;
        $licence = $data['licence'] ?? null;
        $source = $data['source'] ?? null;
        if (!\is_string($url) || !\is_int($width) || !\is_int($height) || !\is_string($licence) || !\is_string($source) || (null !== $artist && !\is_string($artist))) {
            return null;
        }

        return new self($url, $width, $height, $artist, $licence, $source, true === ($data['assessed'] ?? false));
    }

    /**
     * @return array{url: string, width: int, height: int, artist: string|null, licence: string, source: string, assessed: bool}
     */
    public function toArray(): array
    {
        return ['url' => $this->url, 'width' => $this->width, 'height' => $this->height, 'artist' => $this->artist, 'licence' => $this->licence, 'source' => $this->source, 'assessed' => $this->assessed];
    }
}
