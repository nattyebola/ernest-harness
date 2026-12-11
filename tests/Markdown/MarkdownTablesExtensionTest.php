<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class MarkdownTablesExtensionTest extends KernelTestCase
{
    public function testAGithubTableBecomesAnHtmlTableThatScrolls(): void
    {
        $html = $this->render(<<<'MD'
            Files by size:

            | # | File | Size |
            |---|------|-----:|
            | 1 | photo.jpg | 5,4 Mo |
            | 2 | notes.pdf | 861 Ko |
            MD);

        $table = new Crawler($html)->filter('div.table-responsive > table');
        self::assertCount(1, $table);
        self::assertSame(['#', 'File', 'Size'], $table->filter('thead th')->each(static fn (Crawler $th): string => $th->text()));
        self::assertCount(2, $table->filter('tbody tr'));
        self::assertSame('861 Ko', $table->filter('tbody tr')->eq(1)->filter('td')->eq(2)->text());
        self::assertSame('right', $table->filter('tbody td')->eq(2)->attr('align'));
    }

    /**
     * A table wider than its bubble scrolls; a keyboard must reach that scroll, and a screen reader
     * say what got the focus, in the reader's language.
     */
    public function testTheScrollingWrapperIsReachableByKeyboardAndNamed(): void
    {
        $wrapper = new Crawler($this->render("| a | b |\n|---|---|\n| 1 | 2 |"))->filter('div.table-responsive');
        self::assertSame('0', $wrapper->attr('tabindex'));
        self::assertSame('region', $wrapper->attr('role'));
        self::assertSame('Table', $wrapper->attr('aria-label'));

        $locales = self::getContainer()->get(LocaleSwitcher::class);
        $french = $locales->runWithLocale('fr', fn (): string => $this->render("| a |\n|---|\n| 1 |"));
        self::assertSame('Tableau', new Crawler($french)->filter('div.table-responsive')->attr('aria-label'), 'Translated when rendered: the environment is built once per process.');
    }

    public function testATableCellStillEscapesRawHtml(): void
    {
        $html = $this->render("| a |\n|---|\n| <script>alert(1)</script> |");

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testASingleTildeIsNotAStrikethrough(): void
    {
        // Guards the choice of tables only: GFM's strikethrough would strike "5 Mo et " here.
        $html = $this->render('Environ ~5 Mo et ~3 Mo.');

        self::assertStringNotContainsString('<del>', $html);
        self::assertStringContainsString('~5 Mo et ~3 Mo', $html);
    }

    private function render(string $markdown): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate('{{ text|markdown_to_html }}')->render(['text' => $markdown]);
    }
}
