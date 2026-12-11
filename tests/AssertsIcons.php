<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Checks a rendered Bootstrap icon (symfony/ux-icons, ux_icon('bi:…')): the SVG of the file locked in assets/icons/,
 * decorative (aria-hidden, never a title), drawn in the text's color.
 */
trait AssertsIcons
{
    private static function assertIcon(string $name, Crawler $svg, string $message = ''): void
    {
        self::assertCount(1, $svg, $message ?: 'One '.$name.' icon.');
        self::assertSame('svg', $svg->nodeName(), $message);
        self::assertSame('true', $svg->attr('aria-hidden'), $message ?: 'A decorative icon: its control or text names it.');
        self::assertSame('currentColor', $svg->attr('fill'), $message ?: 'In the text\'s color, whatever the theme.');
        self::assertNull($svg->attr('title'), 'Never a title (Everything through Bootstrap).');
        self::assertStringNotContainsString('<title', $svg->html());

        $file = new Filesystem()->readFile(__DIR__.'/../assets/icons/'.str_replace(':', '/', $name).'.svg');
        preg_match_all('/\sd="([^"]+)"/', $file, $paths);
        preg_match_all('/\sd="([^"]+)"/', $svg->outerHtml(), $rendered);
        self::assertNotEmpty($paths[1]);
        self::assertSame($paths[1], $rendered[1], $message ?: 'The '.$name.' icon.');
    }
}
