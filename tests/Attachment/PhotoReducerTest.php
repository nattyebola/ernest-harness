<?php

declare(strict_types=1);

namespace App\Tests\Attachment;

use App\Attachment\PhotoReducer;
use App\Tests\Isolation\TestFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A photo joined to a message is turned upright, reduced and re-encoded without its metadata: what a phone's photo
 * of a document becomes before it is kept and shown to the model.
 */
final class PhotoReducerTest extends TestCase
{
    private Filesystem $filesystem;
    private PhotoReducer $reducer;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->reducer = new PhotoReducer($this->filesystem);
    }

    /**
     * A phone's photo held upright: stored sideways (3200 × 1600, red on the left) with EXIF Orientation 6 and a
     * position. Kept upright (red on top), 1600 px on its longest side, without any EXIF.
     */
    public function testAPhonePhotoIsTurnedUprightReducedAndStrippedOfItsPosition(): void
    {
        $file = $this->file('cours.jpg', TestPhotos::withExif(TestPhotos::jpeg(3200, 1600), orientation: 6, extra: 'GPS 48.8566N 2.3522E'));
        self::assertSame(6, exif_read_data($file)['Orientation'] ?? null, 'The fixture carries what a phone writes.');

        self::assertTrue($this->reducer->reduce($file, 'image/jpeg'));

        $bytes = $this->filesystem->readFile($file);
        self::assertStringNotContainsString('Exif', $bytes);
        self::assertStringNotContainsString('GPS', $bytes);
        $size = getimagesize($file);
        self::assertIsArray($size);
        self::assertSame([800, 1600], [$size[0], $size[1]], 'Turned a quarter, longest side 1600 px.');
        $image = imagecreatefromjpeg($file);
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertGreaterThan(200, $this->red($image, 400, 10), 'The left of the sensor is the top of the photo.');
        self::assertLessThan(60, $this->red($image, 400, 1590));
    }

    /**
     * FrankenPHP's worker mode keeps INI settings from one request to the next: the limit raised for a large photo
     * must not stay raised for the requests after it.
     */
    public function testTheMemoryLimitRaisedForALargePhotoIsLoweredBack(): void
    {
        // 4000 × 3000 × 5 bytes: 60 MB to decode, over a limit 32 MB above what the process uses.
        $file = $this->file('grande.jpg', TestPhotos::jpeg(4000, 3000));
        $before = ini_get('memory_limit');
        $limit = (string) (memory_get_usage() + 32 * 1024 * 1024);
        self::assertNotFalse(ini_set('memory_limit', $limit));
        try {
            self::assertTrue($this->reducer->reduce($file, 'image/jpeg'));

            self::assertSame($limit, ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', (string) $before);
        }
    }

    public function testASmallPhotoKeepsItsSizeButLosesItsMetadata(): void
    {
        $file = $this->file('petite.jpg', TestPhotos::withExif(TestPhotos::jpeg(400, 300), orientation: 1, extra: 'GPS 48.8566N'));

        self::assertTrue($this->reducer->reduce($file, 'image/jpeg'));

        self::assertStringNotContainsString('GPS', $this->filesystem->readFile($file));
        $size = getimagesize($file);
        self::assertIsArray($size);
        self::assertSame([400, 300], [$size[0], $size[1]]);
    }

    public function testAPngKeepsItsTransparency(): void
    {
        $image = imagecreatetruecolor(2000, 1000);
        self::assertInstanceOf(\GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $file = $this->file('schema.png', (string) ob_get_clean());

        self::assertTrue($this->reducer->reduce($file, 'image/png'));

        $reduced = imagecreatefrompng($file);
        self::assertInstanceOf(\GdImage::class, $reduced);
        self::assertSame([1600, 800], [imagesx($reduced), imagesy($reduced)]);
        self::assertSame(127, (imagecolorat($reduced, 10, 10) >> 24) & 0x7F, 'Still transparent.');
    }

    public function testAFileThatIsNotAPhotoIsLeftAlone(): void
    {
        $file = $this->file('faux.jpg', 'Pas une photo.');

        self::assertFalse($this->reducer->reduce($file, 'image/jpeg'));

        self::assertSame('Pas une photo.', $this->filesystem->readFile($file));
    }

    private function file(string $name, string $bytes): string
    {
        $file = TestFiles::directory().'/'.$name;
        $this->filesystem->dumpFile($file, $bytes);

        return $file;
    }

    private function red(\GdImage $image, int $x, int $y): int
    {
        return (imagecolorat($image, $x, $y) >> 16) & 0xFF;
    }
}
