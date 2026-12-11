<?php

declare(strict_types=1);

namespace App\Tests\Voice;

use App\Voice\SpokenText;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * What is read aloud of an answer: its sentences, code, tables and formulas said as a
 * short translated sentence, cut into chunks of whole sentences of about 300 characters.
 */
final class SpokenTextTest extends KernelTestCase
{
    /**
     * @return list<string>
     */
    private function chunks(string $markdown, string $locale = 'fr'): array
    {
        self::bootKernel();

        return self::getContainer()->get(LocaleSwitcher::class)->runWithLocale($locale, static fn (): array => self::getContainer()->get(SpokenText::class)->chunks($markdown));
    }

    public function testMarkdownIsReadAsSentences(): void
    {
        self::assertSame(
            ['Résultat. Le fichier a.txt contient trois lignes. Premier point. Second point, avec ls. Une citation.'],
            $this->chunks("## Résultat\n\nLe fichier **a.txt** contient\ntrois lignes.\n\n- Premier point\n- Second point, avec `ls`\n\n> Une citation\n\n---"),
            'Emphasis and inline code read as their words; headings and list items end like sentences.',
        );
    }

    public function testWhatDoesNotReadBecomesAShortSentence(): void
    {
        $markdown = "Voici le script :\n\n```bash\nls -la\n```\n\n```php\necho 1;\n```\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n```math\n\\frac{x^2 + 1}{2}\n```\n\nVoir https://example.test/doc.";

        self::assertSame(
            ["Voici le script : Je te montre le code à l'écran. Je te montre le tableau à l'écran. Je te montre la formule à l'écran. Voir un lien, à l'écran."],
            $this->chunks($markdown),
            'Two code blocks in a row are said once.',
        );
    }

    public function testADiagramIsSaidToBeOnTheScreen(): void
    {
        self::assertSame(
            ["Le cycle de l'eau : Je te montre un schéma à l'écran. Je te montre le code à l'écran."],
            $this->chunks("Le cycle de l'eau :\n\n```mermaid\nflowchart LR\n  Mer --> Nuage\n```\n\n```bash\nls\n```"),
            'A Mermaid block is drawn on the page: a diagram, not code.',
        );
        self::assertSame(['The diagram is on the screen.'], $this->chunks("~~~ Mermaid\npie\n~~~", 'en'));
    }

    public function testAFigureIsSaidToBeOnTheScreenAndChoicesAreRead(): void
    {
        self::assertSame(
            ["Ces droites sont-elles parallèles ? Je te montre une figure à l'écran. Réponses possibles : Oui, Non."],
            $this->chunks("Ces droites sont-elles parallèles ?\n\n```svg\n<svg viewBox=\"0 0 1 1\"/>\n```\n\n```choices\n- Oui\n- Non\n...\n```"),
            'Someone who reads little hears what to choose.',
        );
        self::assertSame(['Explain it.'], $this->chunks("Explain it.\n\n```choices\n...\n```", 'en'), 'A free answer only: nothing more to say.');
    }

    public function testAMapIsSaidToBeOnTheScreenWithItsTitle(): void
    {
        self::assertSame(
            ["Le Rhône : Je te montre une carte à l'écran : Des Alpes à la mer."],
            $this->chunks("Le Rhône :\n\n```map\ntitle: Des Alpes à la mer\npoint: Lyon\n```"),
        );
        self::assertSame(['I am showing you a map on the screen.'], $this->chunks("```map\npoint: Lyon\n```", 'en'), 'Without a title.');
    }

    public function testUnicodeMathsAndAmountsAreReadAsWritten(): void
    {
        self::assertSame(['Le premier coûte 3 $ et le second 5 $.'], $this->chunks('Le premier coûte 3 $ et le second 5 $'));
        self::assertSame(['12 × 7 = 84, et x² vaut 4.'], $this->chunks('12 × 7 = 84, et x² vaut 4.'), 'Unicode first: read as it is.');
        self::assertSame(['Soit $x$ et \(y\).'], $this->chunks('Soit $x$ et \\\\(y\\\\).'), 'Only a ```math block is a formula: the rest, as written.');
    }

    public function testTheSentencesAreInTheAccountsLanguage(): void
    {
        self::assertSame(['Here it is: The code is on the screen.'], $this->chunks("Here it is:\n\n```\nls\n```", 'en'));
    }

    public function testALongAnswerIsCutIntoChunksOfWholeSentences(): void
    {
        $sentence = 'Cette phrase de test compte à peu près soixante-dix caractères en tout.';
        $chunks = $this->chunks(implode(' ', array_fill(0, 10, $sentence)));

        self::assertCount(3, $chunks);
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(SpokenText::CHUNK, mb_strlen($chunk));
            self::assertStringEndsWith('caractères en tout.', $chunk, 'A chunk ends at a sentence.');
        }
        self::assertSame(implode(' ', array_fill(0, 10, $sentence)), implode(' ', $chunks), 'Nothing is lost.');
    }

    public function testASentenceTooLongForOneChunkIsCutBetweenWords(): void
    {
        $chunks = $this->chunks(implode(', ', array_fill(0, 100, 'un mot')));

        self::assertGreaterThan(1, \count($chunks));
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(SpokenText::CHUNK, mb_strlen($chunk));
        }
    }

    public function testNothingToRead(): void
    {
        self::assertSame([], $this->chunks(''));
        self::assertSame([], $this->chunks("<div>\n</div>\n\n---"));
    }
}
