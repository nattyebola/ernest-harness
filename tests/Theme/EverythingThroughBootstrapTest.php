<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Every piece of UI goes through Bootstrap, so that the account's theme reaches it. The
 * browser draws its dialogs, its validation bubbles and its title tooltips itself, out of the theme's reach.
 * Guards the sources; the rendered pages are covered by FrontTest (novalidate, the confirmation modal).
 */
final class EverythingThroughBootstrapTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    /**
     * @return iterable<string, array{SplFileInfo}>
     */
    public static function templates(): iterable
    {
        foreach (new Finder()->files()->in(self::ROOT.'/templates')->name('*.twig') as $file) {
            yield $file->getRelativePathname() => [$file];
        }
    }

    /**
     * @return iterable<string, array{SplFileInfo}>
     */
    public static function scripts(): iterable
    {
        // Ours only: assets/vendor (importmap) and assets/lib (copied by hand, debt U0) are vendors
        foreach (new Finder()->files()->in(self::ROOT.'/assets')->exclude(['vendor', 'lib'])->name('*.js') as $file) {
            yield $file->getRelativePathname() => [$file];
        }
    }

    #[DataProvider('templates')]
    public function testATemplateNeverUsesTheBrowsersTitleTooltip(SplFileInfo $file): void
    {
        // A title attribute, not the <title> element nor data-bs-title.
        self::assertDoesNotMatchRegularExpression('/(?<![\w-])title=/', $file->getContents(), 'data-bs-toggle="tooltip" data-bs-title="…" instead (assets/bootstrap/tooltips.js).');
    }

    #[DataProvider('scripts')]
    public function testAScriptNeverOpensABrowserDialogNorSetsATitle(SplFileInfo $file): void
    {
        // Comments may name what is forbidden ("never the browser's confirm()"); a // inside a URL is not one.
        $code = (string) preg_replace(['~/\*.*?\*/~s', '~(?<![:\'"])//.*$~m'], '', $file->getContents());
        self::assertDoesNotMatchRegularExpression('/(?<![\w.])(?:window\.)?(?:alert|confirm|prompt)\s*\(/', $code, 'A Bootstrap modal instead (assets/turbo/confirm.js).');
        self::assertDoesNotMatchRegularExpression('/\.title\s*=(?!=)|setAttribute\(\s*[\'"]title[\'"]/', $code, 'setTooltip() instead (assets/bootstrap/tooltips.js).');
    }
}
