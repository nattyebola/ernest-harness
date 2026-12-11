<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class ImagesAsLinksExtensionTest extends KernelTestCase
{
    public function testARemoteImageBecomesALinkTheBrowserDoesNotLoad(): void
    {
        $html = $this->render('Voici : ![le *graphique*](https://attacker.example/p.png?d=secret "Titre")');

        $crawler = new Crawler($html);
        self::assertCount(0, $crawler->filter('img'));
        $link = $crawler->filter('a.markdown-image-link');
        self::assertCount(1, $link);
        self::assertSame('https://attacker.example/p.png?d=secret', $link->attr('href'));
        self::assertSame('nofollow noopener noreferrer', $link->attr('rel'));
        self::assertNull($link->attr('title'), 'Never the browser\'s title: a Bootstrap tooltip.');
        self::assertSame('Titre', $link->attr('data-bs-title'));
        self::assertSame('tooltip', $link->attr('data-bs-toggle'));
        self::assertSame('le graphique', $link->text());
        self::assertCount(1, $link->filter('em'));
    }

    public function testAnImageLinkIsMarkedByADecorativeIcon(): void
    {
        foreach (['![le graphique](https://example.com/p.png)', '![x](javascript:alert(1))'] as $markdown) {
            $icon = new Crawler($this->render($markdown))->filter('a.markdown-image-link > svg.bi');
            self::assertCount(1, $icon, $markdown);
            self::assertSame('true', $icon->attr('aria-hidden'), 'The label alone names the link.');
            self::assertSame('currentColor', $icon->attr('fill'));
        }
    }

    public function testALinkTitleBecomesABootstrapTooltip(): void
    {
        $link = new Crawler($this->render('[docs](https://example.com/docs "La <doc>")'))->filter('a');

        self::assertSame('https://example.com/docs', $link->attr('href'));
        self::assertNull($link->attr('title'));
        self::assertSame('tooltip', $link->attr('data-bs-toggle'));
        self::assertSame('La <doc>', $link->attr('data-bs-title'), 'Escaped as an attribute, read back as plain text.');
    }

    public function testAReferenceImageWithoutAltShowsItsAddress(): void
    {
        $html = $this->render("![][logo]\n\n[logo]: https://cdn.example/l.png");

        $crawler = new Crawler($html);
        self::assertCount(0, $crawler->filter('img'));
        self::assertSame('https://cdn.example/l.png', $crawler->filter('a.markdown-image-link')->text());
    }

    public function testAnUnsafeAddressGetsNoHref(): void
    {
        $html = $this->render('![x](javascript:alert(1))');

        $link = new Crawler($html)->filter('a.markdown-image-link');
        self::assertCount(1, $link);
        self::assertNull($link->attr('href'));
    }

    public function testRawHtmlImagesStayEscaped(): void
    {
        $html = $this->render('<img src="https://attacker.example/p.png">');

        self::assertCount(0, new Crawler($html)->filter('img'));
    }

    private function render(string $markdown): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate('{{ text|markdown_to_html }}')->render(['text' => $markdown]);
    }
}
