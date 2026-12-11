<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use App\Theme\Themes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Themes::DARK follows the stylesheets themselves: a theme whose page background is dark is built for Bootstrap's
 * dark color mode, and is shown in it.
 */
final class ThemesTest extends TestCase
{
    public function testTheDarkListMatchesTheThemesWithADarkPage(): void
    {
        $dark = [];
        foreach (Themes::ALL as $theme) {
            $css = new Filesystem()->readFile(\dirname(__DIR__, 2).'/assets/vendor/bootswatch/dist/'.$theme.'/bootstrap.min.css');
            self::assertSame(1, preg_match('~:root,\[data-bs-theme=light\]\{[^}]*--bs-body-bg:#([0-9a-f]{3,6})[;}]~i', $css, $match), $theme.': light block found');
            if ($this->luminance($match[1]) < 0.25) {
                $dark[] = $theme;
            }
        }

        self::assertSame(Themes::DARK, $dark);
    }

    public function testADarkThemeIsShownInDarkModeALightOneInLightAndTheDefaultInTheSystems(): void
    {
        self::assertSame('dark', Themes::colorMode('darkly'));
        self::assertSame('light', Themes::colorMode('minty'));
        self::assertNull(Themes::colorMode(null), 'The default follows the system: set in the browser.');
        self::assertNull(Themes::colorMode('../../secret'), 'An unknown name is the default.');
        self::assertContains(Themes::DEFAULT_DARK, Themes::DARK, 'Shown in dark mode when the system is dark…');
        self::assertNotContains(Themes::DEFAULT_LIGHT, Themes::DARK, '…and in light mode otherwise.');
    }

    /**
     * Relative luminance (WCAG) of a #rgb or #rrggbb colour, 0 (black) to 1 (white).
     */
    private function luminance(string $hex): float
    {
        $hex = 3 === \strlen($hex) ? $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2] : $hex;
        $channel = static function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));
    }
}
