<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * A wide table scrolls inside its .table-responsive, never the page (mobile first, 375 px). The container must also be
 * a containing block (.position-relative): a .visually-hidden text in a cell is absolutely positioned, and without a
 * positioned ancestor it escapes the scroll container and widens the page (by ~460 px on /admin/evals).
 */
final class ScrollContainersTest extends TestCase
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
        foreach (new Finder()->files()->in(self::ROOT.'/src')->name('*.php') as $file) {
            yield 'src/'.$file->getRelativePathname() => [$file];
        }
    }

    #[DataProvider('sources')]
    public function testEveryTableScrollContainerIsAContainingBlock(SplFileInfo $file): void
    {
        preg_match_all('/class(?:="|\' => \')([^"\']*\btable-responsive\b[^"\']*)/', $file->getContents(), $classes);
        foreach ($classes[1] as $class) {
            self::assertStringContainsString('position-relative', $class, 'table-responsive position-relative: hidden texts stay inside the scroll.');
        }
        $this->addToAssertionCount(1);
    }
}
