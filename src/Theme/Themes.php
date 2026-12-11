<?php

declare(strict_types=1);

namespace App\Theme;

/**
 * The look an account chooses in its preferences (ProfileType): the default (null: Flatly or Darkly after the system's
 * color scheme) or a Bootswatch theme, each a whole Bootstrap stylesheet of its own (importmap.php, assets/vendor/bootswatch/; their Google Fonts import is removed
 * by GoogleFontsImportRemover).
 */
final class Themes
{
    /** Logical path of the themes in AssetMapper. */
    public const string VENDOR_PATH = 'vendor/bootswatch/';

    /** Every Bootswatch 5.3 theme; a new one also needs its importmap:require. */
    public const array ALL = [
        'brite', 'cerulean', 'cosmo', 'cyborg', 'darkly', 'flatly', 'journal', 'litera', 'lumen', 'lux', 'materia', 'minty',
        'morph', 'pulse', 'quartz', 'sandstone', 'simplex', 'sketchy', 'slate', 'solar', 'spacelab', 'superhero', 'united',
        'vapor', 'yeti', 'zephyr',
    ];

    /**
     * The themes made for Bootstrap's dark color mode: a dark page whose light variables (secondary backgrounds,
     * borders, subtle colors) are Bootstrap's light ones; their own dark values only apply under data-bs-theme="dark".
     * They are used as their authors built them (vendor files, never patched). ThemesTest checks the list against the
     * stylesheets.
     */
    public const array DARK = ['cyborg', 'darkly', 'quartz', 'slate', 'solar', 'superhero', 'vapor'];

    /**
     * The default theme (an account without a choice, a visitor), after the system's color scheme: Flatly when it is
     * light, Darkly, built for Bootstrap's dark mode, when it is dark.
     */
    public const string DEFAULT_LIGHT = 'flatly';
    public const string DEFAULT_DARK = 'darkly';

    /**
     * Bootstrap's color mode for a theme (data-bs-theme on <html>): "dark" for a dark theme, "light" otherwise; null
     * for the default (null or an unknown name), which follows the system: set in the browser (base.html.twig).
     */
    public static function colorMode(?string $theme): ?string
    {
        if (!\in_array($theme, self::ALL, true)) {
            return null;
        }

        return \in_array($theme, self::DARK, true) ? 'dark' : 'light';
    }

    /**
     * The stylesheets of a theme, logical paths (AssetMapper) with their media query: the theme's alone, or for the
     * default (null or an unknown name) Flatly and Darkly, each for its system color scheme.
     *
     * @return list<array{path: string, media: string}>
     */
    public static function stylesheets(?string $theme): array
    {
        if (\in_array($theme, self::ALL, true)) {
            return [['path' => self::stylesheet($theme), 'media' => 'all']];
        }

        return [
            ['path' => self::stylesheet(self::DEFAULT_LIGHT), 'media' => '(prefers-color-scheme: light)'],
            ['path' => self::stylesheet(self::DEFAULT_DARK), 'media' => '(prefers-color-scheme: dark)'],
        ];
    }

    /**
     * Logical path (AssetMapper) of a theme's stylesheet.
     */
    public static function stylesheet(string $theme): string
    {
        return self::VENDOR_PATH.'dist/'.$theme.'/bootstrap.min.css';
    }
}
