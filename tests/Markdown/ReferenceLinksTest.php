<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * An answer cut around a block (TextSegments) renders each Markdown piece on its own: a reference-style link still
 * finds its definition when the block stands between them.
 */
final class ReferenceLinksTest extends KernelTestCase
{
    private function render(string $markdown): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('chat/_segments.html.twig', ['text' => $markdown, 'prefix' => 'm1']));
    }

    public function testALinkDefinedAfterAFigureIsALink(): void
    {
        $crawler = $this->render("Voir [la source][1].\n\n```svg\n<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 10 10\"><circle cx=\"5\" cy=\"5\" r=\"4\"/></svg>\n```\n\n[1]: https://example.test/source \"La source\"");

        self::assertCount(1, $crawler->filter('img'), 'The figure is drawn.');
        self::assertSame(['https://example.test/source'], $crawler->filter('a[href^="https://example.test"]')->each(static fn (Crawler $link): ?string => $link->attr('href')));
        self::assertSame('la source', $crawler->filter('a[href^="https://example.test"]')->text());
        self::assertStringNotContainsString('[1]', $crawler->text(), 'No definition shows as text.');
    }

    public function testTheFirstDefinitionOfALabelWinsAsInTheWholeText(): void
    {
        $crawler = $this->render("[1]: https://example.test/first\n\n```svg\n<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 10 10\"/>\n```\n\n[Lien][1]\n\n[1]: https://example.test/second");

        self::assertSame(['https://example.test/first'], $crawler->filter('a[href^="https://example.test"]')->each(static fn (Crawler $link): ?string => $link->attr('href')));
    }
}
