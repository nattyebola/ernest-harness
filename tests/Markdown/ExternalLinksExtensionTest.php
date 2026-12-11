<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Links to another site in markdown_to_html: rel, and the host shown in plain text after the link.
 */
final class ExternalLinksExtensionTest extends KernelTestCase
{
    public function testAnExternalLinkShowsWhereItLeadsAndSendsNoReferrer(): void
    {
        $html = $this->render('Voir [la documentation](https://Docs.Example.org/guide?d=secret "Le guide").');

        $crawler = new Crawler($html);
        $link = $crawler->filter('a');
        self::assertSame('https://Docs.Example.org/guide?d=secret', $link->attr('href'));
        self::assertSame('nofollow noopener noreferrer', $link->attr('rel'));
        self::assertSame('Le guide', $link->attr('data-bs-title'), 'TooltipTitlesExtension still applies.');
        self::assertSame('la documentation', $link->text(), 'The host is next to the link, not inside it.');
        self::assertSame('(docs.example.org)', $crawler->filter('a + span.markdown-link-host')->text());
        self::assertSame('Voir la documentation (docs.example.org).', $crawler->text());
    }

    public function testTheHostShownIsTheOneTheBrowserGoesTo(): void
    {
        $hosts = new Crawler($this->render(
            '[a](https://example.org@attacker.example/) [c](//scheme-relative.example/) '
            .'<https://exаmple.com/> [d](https://ex%41mple.net/)',
        ))->filter('.markdown-link-host')->each(static fn (Crawler $host): string => $host->text());

        self::assertSame([
            '(attacker.example)',     // what stands before "@" is a user name
            '(scheme-relative.example)',
            '(xn--exmple-4nf.com)',   // a Cyrillic "а": in ASCII, it cannot pass for example.com
            '(example.net)',          // percent-encoded letters are decoded by the browser
        ], $hosts);
    }

    public function testLinksWithoutAHostStayAsTheyAre(): void
    {
        $crawler = new Crawler($this->render('[ici](/admin/models) [haut](#top) [écrire](mailto:a@example.org) [x](javascript:alert(1))'));

        self::assertCount(0, $crawler->filter('.markdown-link-host'));
        self::assertCount(0, $crawler->filter('a[rel]'), 'Relative links, anchors and mailto: are left alone.');
        self::assertSame(['/admin/models', '#top', 'mailto:a@example.org', null], $crawler->filter('a')->each(static fn (Crawler $a): ?string => $a->attr('href')));
    }

    public function testAnImageLinkKeepsItsOwnRendering(): void
    {
        $crawler = new Crawler($this->render('![plan](https://img.example/plan.png)'));

        self::assertSame('nofollow noopener noreferrer', $crawler->filter('a.markdown-image-link')->attr('rel'));
        self::assertCount(0, $crawler->filter('.markdown-link-host'));
    }

    public function testCodeIsNeverALink(): void
    {
        $crawler = new Crawler($this->render("`https://example.org`\n\n```\n[a](https://example.org)\n```"));

        self::assertCount(0, $crawler->filter('a, .markdown-link-host'));
    }

    private function render(string $markdown): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate('{{ text|markdown_to_html }}')->render(['text' => $markdown]);
    }
}
