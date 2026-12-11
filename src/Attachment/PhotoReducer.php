<?php

declare(strict_types=1);

namespace App\Attachment;

use Symfony\Component\Filesystem\Filesystem;

/**
 * A photo joined to a message, made fit to be kept and shown to the model: turned upright
 * (EXIF orientation), reduced to MAX_SIDE pixels on its longest side, and re-encoded in its own format, which leaves
 * every metadata behind (EXIF, and with it the GPS position of a phone's photo). Always re-encoded, even a small one.
 *
 * Through GD and exif (Dockerfile): the php container decodes the user's file here, where the files panel never did,
 * rather than in the sandbox.
 */
final readonly class PhotoReducer
{
    /** Longest side kept: enough to read a page of a lesson, about what the providers reduce a photo to anyway. */
    public const int MAX_SIDE = 1600;

    private const int JPEG_QUALITY = 85;
    private const int WEBP_QUALITY = 85;
    private const int PNG_COMPRESSION = 6;

    /**
     * Memory a decoded photo may take: GD holds 4 bytes a pixel (plus its reduced copy), so a 48 MP photo needs about
     * 200 MB, over PHP's 128 MB. The limit is raised for this photo up to that, then lowered back; a larger photo is
     * refused (MessageSender).
     */
    private const int MAX_MEMORY = 512 * 1024 * 1024;
    private const int BYTES_PER_PIXEL = 5;
    private const int MEMORY_MARGIN = 64 * 1024 * 1024;

    public function __construct(
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Rewrites the file in place; false (file untouched) when it cannot be decoded as the given type. GD's warnings
     * on a broken file are not errors here: the caller then refuses the file (MessageSender::checkAttachments()).
     *
     * @param string $mediaType one of Attachment::IMAGE_TYPES, read from the content
     */
    public function reduce(string $file, string $mediaType): bool
    {
        $limit = ini_get('memory_limit');
        if (!$this->memoryFor($file)) {
            return false;
        }
        try {
            return $this->reencode($file, $mediaType);
        } finally {
            // FrankenPHP's worker mode keeps INI settings from one request to the next: the raised limit must not
            // outlive this photo. The pictures are freed by now (reencode()'s locals), so it can be lowered back.
            ini_set('memory_limit', $limit);
        }
    }

    private function reencode(string $file, string $mediaType): bool
    {
        $image = @match ($mediaType) {
            'image/jpeg' => imagecreatefromjpeg($file),
            'image/png' => imagecreatefrompng($file),
            'image/webp' => imagecreatefromwebp($file),
            default => false,
        };
        if (!$image instanceof \GdImage) {
            return false;
        }

        // Reduced first: turning the smaller picture takes less memory.
        $image = $this->fitted($image);
        if ('image/jpeg' === $mediaType) {
            $image = $this->upright($image, $file);
        }
        // A PNG or WebP keeps its transparency.
        imagealphablending($image, false);
        imagesavealpha($image, true);

        // GD writes to a stream; the file itself goes through Filesystem.
        ob_start();
        try {
            $written = match ($mediaType) {
                'image/jpeg' => imagejpeg($image, null, self::JPEG_QUALITY),
                'image/png' => imagepng($image, null, self::PNG_COMPRESSION),
                default => imagewebp($image, null, self::WEBP_QUALITY),
            };
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if (!$written || '' === $bytes) {
            return false;
        }
        $this->filesystem->dumpFile($file, $bytes);

        return true;
    }

    /**
     * The picture as the camera held it: a phone stores it as the sensor read it and says how to turn it (EXIF
     * Orientation, 1 to 8), which re-encoding would lose.
     */
    private function upright(\GdImage $image, string $file): \GdImage
    {
        $exif = @exif_read_data($file);
        $orientation = \is_array($exif) && \is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;

        // imagerotate() turns counterclockwise: -90 is a quarter turn clockwise.
        [$angle, $flip] = match ($orientation) {
            2 => [0, \IMG_FLIP_HORIZONTAL],
            3 => [180, null],
            4 => [0, \IMG_FLIP_VERTICAL],
            5 => [-90, \IMG_FLIP_HORIZONTAL],
            6 => [-90, null],
            7 => [90, \IMG_FLIP_HORIZONTAL],
            8 => [90, null],
            default => [0, null],
        };
        if (0 !== $angle) {
            $rotated = imagerotate($image, $angle, 0);
            $image = false === $rotated ? $image : $rotated;
        }
        if (null !== $flip) {
            imageflip($image, $flip);
        }

        return $image;
    }

    private function fitted(\GdImage $image): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);
        if ($longest > self::MAX_SIDE) {
            $ratio = self::MAX_SIDE / $longest;
            $scaled = imagescale($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)), \IMG_BICUBIC);
            $image = false === $scaled ? $image : $scaled;
        }

        return $image;
    }

    /**
     * Raises PHP's memory limit for this photo (reduce() lowers it back) when the photo needs it (read from its header, nothing decoded);
     * false when it would need more than MAX_MEMORY.
     */
    private function memoryFor(string $file): bool
    {
        $size = @getimagesize($file);
        if (false === $size) {
            return false;
        }
        $needed = $size[0] * $size[1] * self::BYTES_PER_PIXEL + memory_get_usage() + self::MEMORY_MARGIN;
        if ($needed > self::MAX_MEMORY) {
            return false;
        }
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if (-1 !== $limit && $needed > $limit) {
            ini_set('memory_limit', (string) $needed);
        }

        return true;
    }
}
