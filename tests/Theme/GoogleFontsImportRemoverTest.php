<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use App\Theme\Themes;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The themes as AssetMapper serves them: no request to Google, whatever the theme.
 */
final class GoogleFontsImportRemoverTest extends KernelTestCase
{
    public function testNoThemeServedImportsGoogleFonts(): void
    {
        $assets = self::getContainer()->get(AssetMapperInterface::class);
        $imported = 0;
        foreach (Themes::ALL as $theme) {
            $asset = $assets->getAsset(Themes::stylesheet($theme));
            self::assertNotNull($asset, $theme.': installed (importmap.php)');
            $downloaded = new Filesystem()->readFile($asset->sourcePath);
            $imported += (int) str_contains($downloaded, 'fonts.googleapis.com');
            // AssetMapper keeps no content when no compiler changed the file: it then serves the file itself.
            $served = $asset->content ?? $downloaded;
            // Booleans and lengths, not the stylesheet itself: a failure would print 230 KB of CSS.
            self::assertFalse(str_contains($served, 'fonts.googleapis.com') || str_contains($served, 'fonts.gstatic.com'), $theme.': no request to Google');
            self::assertTrue(str_contains($served, 'Bootswatch'), $theme.': the rest of the stylesheet is kept');
            // The whole import goes, not up to the first ";" of its URL (wght@400;500;700 left "500;700&display=swap);").
            self::assertFalse(str_contains($served, 'display=swap'), $theme.': the whole import line goes');
            $import = 1 === preg_match('~@import url\([^)]*\)[^;]*;~', $downloaded, $match) ? \strlen($match[0]) : 0;
            self::assertSame(\strlen($downloaded) - $import, \strlen($served), $theme.': only the import line goes');
        }
        self::assertSame(20, $imported, 'The downloaded files are left as they are: 20 themes import Google Fonts (Bootswatch 5.3.8).');
    }

    public function testTheDefaultIsFlatlyOrDarklyAfterTheSystem(): void
    {
        $default = [
            ['path' => 'vendor/bootswatch/dist/flatly/bootstrap.min.css', 'media' => '(prefers-color-scheme: light)'],
            ['path' => 'vendor/bootswatch/dist/darkly/bootstrap.min.css', 'media' => '(prefers-color-scheme: dark)'],
        ];
        self::assertSame($default, Themes::stylesheets(null));
        self::assertSame($default, Themes::stylesheets('../../secret'), 'An unknown name is the default, never a path.');
        self::assertSame([['path' => 'vendor/bootswatch/dist/minty/bootstrap.min.css', 'media' => 'all']], Themes::stylesheets('minty'));
    }
}
