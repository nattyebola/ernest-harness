<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\BrowserBlock;
use App\Markdown\Block\DiagramBlock;
use App\Markdown\Block\FormulaBlock;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The block types an answer may hold, and which texts hold one: a fenced block of their language.
 */
final class AnswerBlocksTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{?string, string, bool}>
     */
    public static function texts(): iterable
    {
        yield 'backticks' => ["Voici :\n\n```mermaid\nflowchart LR\n  A --> B\n```", DiagramBlock::LANGUAGE, true];
        yield 'tildes, indented, upper case, longer fence' => ["   ~~~~ Mermaid\npie\n~~~~", DiagramBlock::LANGUAGE, true];
        yield 'another language' => ["```bash\nls\n```", DiagramBlock::LANGUAGE, false];
        yield 'a word starting the same' => ["```mermaidjs\nx\n```", DiagramBlock::LANGUAGE, false];
        yield 'mentioned in a sentence' => ['Un bloc ```mermaid dessine un schéma.', DiagramBlock::LANGUAGE, false];
        yield 'indented four spaces (code, not a fence)' => ["    ```mermaid\n    x\n    ```", DiagramBlock::LANGUAGE, false];
        yield 'a math block' => ["La formule :\n\n```math\n\\frac{a}{b}\n```", FormulaBlock::LANGUAGE, true];
        yield 'math with tildes, indented' => ["  ~~~~ math\nx^2\n~~~~", FormulaBlock::LANGUAGE, true];
        yield 'unicode maths' => ['12 × 7 = 84, x², √2', FormulaBlock::LANGUAGE, false];
        yield 'a price' => ['Ça coûte 5 $.', FormulaBlock::LANGUAGE, false];
        yield 'old delimiters are text' => ['Soit $x^2$, $$y$$, \\(z\\) et \\[t\\].', FormulaBlock::LANGUAGE, false];
        yield 'a longer language' => ["```mathematica\nx\n```", FormulaBlock::LANGUAGE, false];
        yield 'empty' => ['', DiagramBlock::LANGUAGE, false];
        yield 'no text' => [null, DiagramBlock::LANGUAGE, false];
    }

    #[DataProvider('texts')]
    public function testATextHoldsABlockWhenAFenceOpensItsLanguage(?string $text, string $language, bool $expected): void
    {
        self::assertSame($expected, AnswerBlocks::holds($text, $language));
    }

    public function testTheBrowserDrawsDiagramsAndFormulasOrderedByController(): void
    {
        $controllers = static fn (?string $text): array => array_map(static fn (BrowserBlock $block): string => $block->controller(), Blocks::all()->drawnInBrowser($text));

        self::assertSame(['diagram', 'math'], $controllers("```math\nx\n```\n\n```mermaid\npie\n```\n\n```math\ny\n```"));
        self::assertSame([], $controllers("```svg\n<svg/>\n```\n\n```choices\n- a\n```\n\n```map\npoint: Lyon\n```\n\n```image\nsubject: Lion\n```"), 'Shown by the server.');
        self::assertSame(['mermaid', 'math'], Blocks::all()->languagesDrawnInBrowser());
    }

    public function testTheContainerKnowsEveryBlockOfTheTests(): void
    {
        $languages = self::getContainer()->get(AnswerBlocks::class)->languages();
        sort($languages);

        self::assertSame(['choices', 'image', 'map', 'math', 'mermaid', 'scene', 'svg'], $languages);
        self::assertEqualsCanonicalizing($languages, Blocks::all()->languages(), 'tests/Markdown/Blocks.php lists them all.');
    }
}
