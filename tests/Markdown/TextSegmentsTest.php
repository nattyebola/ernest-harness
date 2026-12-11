<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Block\Choices;
use App\Markdown\Block\ChoicesBlock;
use App\Markdown\Block\DiagramBlock;
use App\Markdown\Block\Figure;
use App\Markdown\Block\FigureBlock;
use App\Markdown\Block\FormulaBlock;
use App\Markdown\Block\Placeholder;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A final answer cut around its ```svg and ```choices blocks, and how each block is read.
 */
final class TextSegmentsTest extends TestCase
{
    public function testTopLevelClosedReadableBlocksAreCutOutInOrder(): void
    {
        $markdown = <<<'MD'
            Intro.

            ```svg
            <svg viewBox="0 0 10 10"><title> Two
              lines </title></svg>
            ```

            ```choices
            - Yes
            - No
            ```
            Between.

            ~~~~ Choices
            [ ] 4
            - [x] 10
            …
            ~~~~
            MD;

        $segments = new TextSegments(Blocks::all())->of($markdown);

        self::assertSame([null, FigureBlock::LANGUAGE, ChoicesBlock::LANGUAGE, null, ChoicesBlock::LANGUAGE], array_map(static fn (TextSegment $segment): ?string => $segment->type?->language(), $segments));
        self::assertSame('Intro.', trim($segments[0]->text));
        $figure = $segments[1]->block;
        self::assertInstanceOf(Figure::class, $figure);
        self::assertSame('Two lines', $figure->title);
        self::assertSame([false, false, true, false, true], array_map(static fn (TextSegment $segment): bool => $segment->isQuestion(), $segments));
        self::assertSame([0, 1], [$segments[2]->number, $segments[4]->number], 'Questions are numbered in order.');
        self::assertEquals(new Choices(['Yes', 'No'], false, false), $segments[2]->block);
        self::assertEquals(new Choices(['4', '10'], true, true), $segments[4]->block, 'Any case, tildes, ticked boxes and the ellipsis character.');
        self::assertSame('Between.', trim($segments[3]->text));
    }

    public function testAnyOtherBlockStaysInTheMarkdown(): void
    {
        $markdown = "- a list\n  ```choices\n  - inside\n  ```\n\n```choices\nnot an option\n```\n\n```choices\n- cut";

        $segments = new TextSegments(Blocks::all())->of($markdown);

        self::assertCount(1, $segments, 'Nested, unreadable or unclosed: shown as code.');
        self::assertSame($markdown, $segments[0]->text);
        self::assertSame([], new TextSegments(Blocks::all())->questions($markdown));
        self::assertEquals([new TextSegment('Plain text.')], new TextSegments(Blocks::all())->of('Plain text.'));
    }

    public function testAFigureTheBrowserCannotDrawIsStillCutOutWithoutAnImage(): void
    {
        $segments = new TextSegments(Blocks::all())->of("```svg\n<svg><g></svg>\n```");

        self::assertSame(FigureBlock::LANGUAGE, $segments[0]->type?->language());
        self::assertEquals(new Figure(), $segments[0]->block, 'Its code is shown under a note (chat/_figure.html.twig).');
    }

    public function testAFigureIsAnImageWithTheNamespaceItNeeds(): void
    {
        $figures = new FigureBlock();
        $figure = $figures->read('<svg viewBox="0 0 10 10"><script>alert(1)</script><circle cx="5" cy="5" r="4"/></svg>');
        self::assertTrue($figure->drawable());
        self::assertNull($figure->title);
        $svg = base64_decode(substr((string) $figure->src, \strlen('data:image/svg+xml;base64,')), true);
        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script><circle cx="5" cy="5" r="4"/></svg>', $svg, 'Every element in the namespace; a script never runs in an image.');

        self::assertFalse($figures->read('<html><body/></html>')->drawable(), 'Another root.');
        $entity = $figures->read('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg>&x;</svg>');
        self::assertStringNotContainsString('root:', base64_decode(substr($entity->src ?? '', \strlen('data:image/svg+xml;base64,')), true) ?: '', 'No external entity is read.');
        self::assertFalse($figures->read('<svg>'.str_repeat('<g/>', 20_000).'</svg>')->drawable(), 'Too big.');
        self::assertFalse($figures->read('')->drawable());
    }

    public function testChoicesOptionsAndLimits(): void
    {
        self::assertEquals(new Choices(['Paris', 'Lyon'], false, false), Choices::parse("1. Paris\n2) Lyon\n"));
        self::assertEquals(new Choices([], false, true), Choices::parse('...'), 'A free answer only.');
        self::assertEquals(new Choices(['a', 'b'], true, true), Choices::parse("[ ] a\n[ ] b\n- ..."), 'The free answer written as an option (Claude Haiku 5.5, real run).');
        self::assertEquals(new Choices(['a'], false, true), Choices::parse("- a\n- …\n"));
        self::assertEquals(new Choices(['Paris', 'Lyon'], true, false), Choices::parse("1. [ ] Paris\n2) [ ] Lyon"), 'Numbered boxes are boxes.');
        self::assertTrue(new Choices(['a'], false, false)->isSingle());
        self::assertFalse(new Choices(['a'], false, true)->isSingle());
        self::assertNull(Choices::parse(''), 'Nothing to choose.');
        self::assertNull(Choices::parse(implode("\n", array_map(static fn (int $i): string => '- '.$i, range(1, Choices::MAX_OPTIONS + 1)))));
        self::assertNull(Choices::parse('- '.str_repeat('a', Choices::MAX_OPTION_LENGTH + 1)));
    }

    /**
     * In a final answer, the blocks the browser draws wait in a skeleton until drawn.
     */
    public function testAFinalAnswersClosedBrowserBlocksArePendingUntilDrawn(): void
    {
        $segments = new TextSegments(Blocks::all())->of("Le cycle :\n\n```mermaid\nflowchart LR\n  A --> B\n```\n\n```math\nx^2\n```\n\n```mermaid\npie");

        self::assertSame([null, DiagramBlock::LANGUAGE, FormulaBlock::LANGUAGE, null], array_map(static fn (TextSegment $segment): ?string => $segment->type?->language(), $segments));
        self::assertSame("flowchart LR\n  A --> B\n", $segments[1]->text, 'Its code as written, under "Show the code".');
        self::assertNull($segments[1]->block, 'Not read: the browser draws it.');
        self::assertSame(3, $segments[1]->pending?->lines, 'A horizontal diagram: a few lines.');
        self::assertSame(1, $segments[2]->pending?->lines, 'A formula: one line.');
        self::assertSame("```mermaid\npie", trim($segments[3]->text), 'A cut answer (a stopped turn): code, as before.');
    }

    /**
     * While a text is written, every block is a skeleton, closed or not, never read.
     */
    public function testEveryTopLevelBlockIsPendingWhileWritten(): void
    {
        $markdown = <<<'MD'
            Intro.

            ```svg
            <svg viewBox="0 0 300 100">
            ```

            - a list
              ```map
              frame: France
              ```

            ```bash
            ls
            ```

            ```choices
            - Oui
            - Non
            - Peut-être
            MD;

        $segments = new TextSegments(Blocks::all())->whileWriting($markdown);

        self::assertSame([null, FigureBlock::LANGUAGE, null, ChoicesBlock::LANGUAGE], array_map(static fn (TextSegment $segment): ?string => $segment->type?->language(), $segments));
        self::assertSame([false, true, false, true], array_map(static fn (TextSegment $segment): bool => $segment->pending instanceof Placeholder, $segments));
        self::assertNull($segments[1]->block, 'Never read while written: an unreadable SVG so far.');
        self::assertSame('33.3333', $segments[1]->pending?->heightPercent(), 'A figure: the proportions of its viewBox, already written.');
        self::assertStringContainsString('```map', $segments[2]->text, 'Nested in a list: code, as in a final answer.');
        self::assertStringContainsString("```bash\nls\n```", $segments[2]->text, 'Any other language: code.');
        self::assertSame(3, $segments[3]->pending?->lines, 'Unclosed questions: one line per answer written so far.');
        self::assertEquals([new TextSegment('Plain text.')], new TextSegments(Blocks::all())->whileWriting('Plain text.'));
    }

    public function testEachBlockKeepsAboutItsRoom(): void
    {
        $figures = new FigureBlock();
        self::assertSame('50.0000', $figures->placeholder('<svg width="200" height="100">')->heightPercent(), 'Width and height without a viewBox.');
        self::assertSame('75.0000', $figures->placeholder('<sv')->heightPercent(), 'Nothing written yet: 4:3.');
        self::assertSame('200.0000', $figures->placeholder('<svg viewBox="0 0 10 1000">')->heightPercent(), 'Never taller than twice its width.');
        self::assertSame('30rem', $figures->placeholder('')->maxWidth, 'As wide as a figure gets.');
        self::assertSame(['100.0000', 4, '40rem'], [Blocks::map()->placeholder('')->heightPercent(), Blocks::map()->placeholder('')->lines, Blocks::map()->placeholder('')->maxWidth], 'A map, its title, legend and credit.');
        $diagrams = new DiagramBlock();
        self::assertSame([null, 3], [$diagrams->placeholder("graph RL\n  A --> B")->heightPercent(), $diagrams->placeholder('flowchart LR')->lines], 'A horizontal flowchart: a row of nodes, a few lines tall at any width.');
        self::assertSame(['166.6667', '20rem'], [$diagrams->placeholder("\nflowchart TD\n  A")->heightPercent(), $diagrams->placeholder('stateDiagram-v2')->maxWidth], 'Top-down (the default direction) or states: narrow and tall.');
        self::assertSame('166.6667', $diagrams->placeholder('flowchart')->heightPercent(), 'A flowchart without a direction yet is top-down.');
        self::assertSame(['100.0000', '75.0000', '75.0000'], [$diagrams->placeholder('sequenceDiagram')->heightPercent(), $diagrams->placeholder('pie title Pets')->heightPercent(), $diagrams->placeholder('')->heightPercent()]);
        self::assertSame(['75.0000', 2], [Blocks::image()->placeholder('')->heightPercent(), Blocks::image()->placeholder('')->lines], 'The carousel, its credit and buttons.');
        self::assertSame([null, 1], [new ChoicesBlock()->placeholder('')->heightPercent(), new ChoicesBlock()->placeholder('')->lines], 'At least one line.');
        self::assertEquals(new TranslatableMessage('chat.pending.diagram'), new DiagramBlock()->placeholder('')->label, 'Named for screen readers.');
    }
}
