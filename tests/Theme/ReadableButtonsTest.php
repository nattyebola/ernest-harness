<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Bootswatch themes compile btn-outline-* with their fixed colors, whose text falls
 * to ~2:1 on some themes (Darkly, Minty, Superhero's Stop at 2.28:1). Our buttons are .btn-quiet (the mode's body
 * color), .btn-quiet-primary/-danger/-success (the mode's *-text-emphasis, app.css) or Bootstrap's filled ones.
 */
final class ReadableButtonsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    /**
     * @return iterable<string, array{SplFileInfo}>
     */
    public static function sources(): iterable
    {
        foreach (new Finder()->files()->in(self::ROOT.'/templates')->name('*.twig') as $file) {
            yield 'templates/'.$file->getRelativePathname() => [$file];
        }
        // Ours only: assets/vendor (importmap) and assets/lib (copied by hand, debt U0) are vendors
        foreach (new Finder()->files()->in(self::ROOT.'/assets')->exclude(['vendor', 'lib'])->name('*.js') as $file) {
            yield 'assets/'.$file->getRelativePathname() => [$file];
        }
        foreach (new Finder()->files()->in(self::ROOT.'/src')->name('*.php') as $file) {
            yield 'src/'.$file->getRelativePathname() => [$file];
        }
    }

    #[DataProvider('sources')]
    public function testNoButtonUsesAnOutlineClassOfTheTheme(SplFileInfo $file): void
    {
        self::assertDoesNotMatchRegularExpression('/\bbtn-outline-/', $file->getContents(), 'btn-quiet, btn-quiet btn-quiet-primary|danger|success, or a filled button instead (app.css).');
    }
}
