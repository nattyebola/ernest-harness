<?php

declare(strict_types=1);

namespace App\Tests\Attachment;

/**
 * Synthetic photos for the attachment tests: drawn by GD, with an EXIF segment like a phone's.
 */
final class TestPhotos
{
    /**
     * A JPEG, red on its left half and blue on its right.
     *
     * @param positive-int $width
     * @param positive-int $height
     */
    public static function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        if (!$image instanceof \GdImage) {
            throw new \RuntimeException('GD could not create the image.');
        }
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * An EXIF segment (APP1) right after the JPEG's start: a big-endian TIFF header, one IFD entry for Orientation,
     * then free bytes standing for the rest a phone writes (its GPS position).
     */
    public static function withExif(string $jpeg, int $orientation, string $extra): string
    {
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"
            ."\x00\x01"
            ."\x01\x12\x00\x03\x00\x00\x00\x01".pack('n', $orientation)."\x00\x00"
            ."\x00\x00\x00\x00"
            .$extra;
        $segment = "Exif\x00\x00".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', \strlen($segment) + 2).$segment.substr($jpeg, 2);
    }
}
