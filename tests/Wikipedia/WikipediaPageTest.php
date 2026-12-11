<?php

declare(strict_types=1);

namespace App\Tests\Wikipedia;

use App\Tests\TestTranslator;
use App\Wikipedia\WikipediaArticle;
use App\Wikipedia\WikipediaPage;
use App\Wikipedia\WikipediaText;
use PHPUnit\Framework\TestCase;

/**
 * The file the model reads and the overview of a call alone, from TextExtracts' plain text (synthetic article).
 */
final class WikipediaPageTest extends TestCase
{
    private const string TEXT = "L'okapi est un mammifère d'Afrique centrale.\nIl vit dans la forêt.\n\n\n== Description ==\nRayures sur les pattes.\n\n\n=== Taille ===\n1,5 m au garrot.\n\n=== Couleur ===\n\n\n== L'okapi et l'homme ==\nDécouvert en 1901.\n\n== Galerie ==\n\n\n== Notes et références ==\n\n=== Notes ===\n\n=== Références ===\n\n\n== Liens externes ==\n";

    public function testEmptySectionsAreDropped(): void
    {
        self::assertSame(
            [[1, 'Description'], [2, 'Taille'], [1, 'L\'okapi et l\'homme']],
            $this->page()->sections(),
            'Sections that only held markup (gallery, references, links) leave nothing but their heading: dropped, with their empty subsections.',
        );
        self::assertStringNotContainsString("\n\n\n", $this->page()->body, 'Blank lines collapsed.');
    }

    public function testTheFileSaysWhereTheTextComesFrom(): void
    {
        $content = $this->page()->content(new \DateTimeImmutable('2026-12-08'), TestTranslator::create('fr'));

        self::assertStringStartsWith("Okapi\nSource : Wikipédia (fr), https://fr.wikipedia.org/wiki/Okapi\nLicence : CC BY-SA 4.0, texte lu le 2026-12-08\n\nL'okapi est un mammifère", $content);
        self::assertStringEndsWith("Découvert en 1901.\n", $content);
    }

    public function testTheOverviewShowsTheIntroductionAndTheSections(): void
    {
        $page = $this->page();
        $overview = $page->overview('scratch/wikipedia/Okapi.txt', TestTranslator::create('fr'));
        $lines = substr_count($page->content(new \DateTimeImmutable(), TestTranslator::create('fr')), "\n");

        self::assertSame(<<<TXT
            Wikipédia (fr) : Okapi, https://fr.wikipedia.org/wiki/Okapi
            Article entier dans scratch/wikipedia/Okapi.txt ({$lines} lignes), licence CC BY-SA 4.0.

            L'okapi est un mammifère d'Afrique centrale.
            Il vit dans la forêt.

            Sections :
            - Description
              - Taille
            - L'okapi et l'homme

            [lis une section : sed -n '/^== Description ==/,/^== /p' scratch/wikipedia/Okapi.txt ; cherche un mot : grep -n -i 'mot' scratch/wikipedia/Okapi.txt]
            TXT, $overview);
    }

    public function testTheExampleSkipsATitleThatWouldEndTheQuotes(): void
    {
        $page = $this->page("Intro.\n\n== L'œuvre ==\nTexte.\n\n== Héritage ==\nTexte.");

        self::assertStringContainsString("sed -n '/^== Héritage ==/,/^== /p'", $page->overview('scratch/wikipedia/X.txt', TestTranslator::create('fr')));
    }

    public function testALongIntroductionIsCutAtALine(): void
    {
        $intro = implode("\n", array_fill(0, 200, str_repeat('mot ', 10)));
        $cut = $this->page($intro."\n\n== Suite ==\nTexte.")->intro();

        self::assertLessThanOrEqual(WikipediaPage::INTRO_LENGTH + 4, mb_strlen($cut));
        self::assertStringEndsWith("mot\n[…]", $cut);
    }

    private function page(string $text = self::TEXT): WikipediaPage
    {
        return new WikipediaPage(new WikipediaText(new WikipediaArticle('fr', 'Okapi', null, null), 'https://fr.wikipedia.org/wiki/Okapi', $text));
    }
}
