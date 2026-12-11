<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * A link that opens a new tab says so in its accessible name, not only with an icon or a tooltip: a visually hidden
 * "(opens in a new tab)", translation key link.new_tab.
 */
final class NewTabLinksTest extends TestCase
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

    #[DataProvider('templates')]
    public function testALinkOpeningANewTabSaysSo(SplFileInfo $file): void
    {
        preg_match_all('#<a\b[^>]*\btarget="_blank"[^>]*>.*?</a>#s', $file->getContents(), $links);
        foreach ($links[0] as $link) {
            self::assertStringContainsString("'link.new_tab'|trans", $link, 'A visually hidden {{ \'link.new_tab\'|trans }} inside the link.');
        }
        $this->addToAssertionCount(1);
    }
}
