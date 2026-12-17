<?php

declare(strict_types=1);

namespace App\Markdown;

use App\Markdown\Block\AnswerBlock;
use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\BrowserBlock;
use App\Markdown\Block\ServerBlock;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * An answer's text cut around its blocks (AnswerBlock), the Markdown between them rendered as usual
 * (chat/_segments.html.twig).
 *
 * A final answer (of()): the blocks the server shows (ServerBlock: ```svg figures, ```choices questions, ```map maps,
 * ```image photos), closed and readable (ServerBlock::read()), and the closed blocks the
 * browser draws (BrowserBlock: ```mermaid, ```math), pending until their controller replaces them. A text being written
 * (whileWriting()): every block, closed or not, pending (a skeleton of about its size, its code under "Show the code"),
 * so the bubble does not grow line by line then jump to the block's size.
 *
 * Only blocks at the top of the document are cut out; any other stays in the Markdown, shown as code. The cut follows
 * the lines CommonMark gives each block, so a fence inside another block is never mistaken for one. Each Markdown
 * piece is rendered on its own, after every reference definition of the text: a "[text][1]" finds its "[1]: …" in
 * another piece.
 */
final readonly class TextSegments
{
    private MarkdownParser $parser;

    public function __construct(private AnswerBlocks $blocks)
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        // Tables, as on the page (MarkdownTablesExtension): a table's lines are a block of their own.
        $environment->addExtension(new TableExtension());
        $this->parser = new MarkdownParser($environment);
    }

    /**
     * Whether the text has anything this class cuts out (cheap: no parsing).
     */
    public function apply(?string $markdown): bool
    {
        return $this->blocks->holdsAny($markdown);
    }

    /**
     * A final answer's segments: the blocks the server shows read, those the browser draws pending.
     *
     * @return list<TextSegment> in order; a text without a block cut out is one Markdown segment
     */
    public function of(string $markdown): array
    {
        return $this->cut($markdown, static function (AnswerBlock $type, string $code, int $number, bool $closed): ?TextSegment {
            if (!$closed) {
                // A cut answer (a stopped turn): shown as code
                return null;
            }
            if ($type instanceof BrowserBlock) {
                return new TextSegment($code, $type, null, $number, $type->placeholder($code));
            }
            $read = $type instanceof ServerBlock ? $type->read($code) : null;

            return null === $read ? null : new TextSegment($code, $type, $read, $number);
        });
    }

    /**
     * A text being written (a running turn): every block pending, closed or not, never read (a map would be drawn, a
     * database queried, at every re-render of the bubble).
     *
     * @return list<TextSegment>
     */
    public function whileWriting(string $markdown): array
    {
        return $this->cut($markdown, static fn (AnswerBlock $type, string $code, int $number): TextSegment => new TextSegment($code, $type, null, $number, $type->placeholder($code)));
    }

    /**
     * The code of the blocks of one language this class would cut out, without reading them (ServerBlock::read() may
     * draw a map or query the database): what the worker needs to find the photos a turn names (BankImages).
     *
     * @return list<string>
     */
    public function codesOf(string $markdown, string $language): array
    {
        if (!$this->apply($markdown)) {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $codes = [];
        foreach ($this->parser->parse($markdown)->children() as $block) {
            if ($block instanceof FencedCode && $this->closed($block, $lines) && $language === AnswerBlocks::language($block)) {
                $codes[] = $block->getLiteral();
            }
        }

        return $codes;
    }

    /**
     * The questions of a text, in order (what a form asks).
     *
     * @return list<TextSegment>
     */
    public function questions(string $markdown): array
    {
        return array_values(array_filter($this->of($markdown), static fn (TextSegment $segment): bool => $segment->isQuestion()));
    }

    /**
     * A Markdown piece cut before its last paragraph, what words the question that follows it: with its heading, and
     * with what comes after it (a list, a quote).
     *
     * @return list<TextSegment> what comes before, if anything, then the wording
     */
    public function beforeWording(TextSegment $markdown): array
    {
        $document = $this->parser->parse($markdown->text);
        $blocks = array_values(array_filter(iterator_to_array($document->children()), static fn (Node $block): bool => $block instanceof AbstractBlock));
        $wording = array_find_key(array_reverse($blocks, true), static fn (AbstractBlock $block): bool => $block instanceof Paragraph || $block instanceof Heading);
        if (null === $wording) {
            return [$markdown];
        }
        if ($wording > 0 && $blocks[$wording] instanceof Paragraph && $blocks[$wording - 1] instanceof Heading) {
            --$wording;
        }
        if (0 === $wording) {
            return [$markdown];
        }

        $lines = preg_split('/\r\n|\r|\n/', $markdown->text) ?: [];
        $definitions = $this->definitions($document);
        $start = (int) $blocks[$wording]->getStartLine();
        $segments = [];
        $this->addMarkdown($segments, $lines, (int) $blocks[0]->getStartLine(), $start - 1, $definitions);
        $this->addMarkdown($segments, $lines, $start, \count($lines), $definitions);

        return $segments;
    }

    /**
     * The text cut around the top-level blocks of a known type for which $segmentOf makes a segment.
     *
     * @param \Closure(AnswerBlock, string, int, bool): ?TextSegment $segmentOf given the block's type, its code, its rank
     *                                                                          among the blocks of its type cut so far, and
     *                                                                          whether it is closed
     *
     * @return list<TextSegment>
     */
    private function cut(string $markdown, \Closure $segmentOf): array
    {
        if (!$this->apply($markdown)) {
            return [new TextSegment($markdown)];
        }

        // CommonMark counts lines from 1, split on any line ending.
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $segments = [];
        // The first line not yet in a segment.
        $next = 1;
        // Blocks cut out so far, by language: each block's rank among those of its type.
        $counts = [];
        $document = $this->parser->parse($markdown);
        $definitions = $this->definitions($document);
        foreach ($document->children() as $block) {
            $type = $block instanceof FencedCode ? $this->blocks->of($block) : null;
            if (!$block instanceof FencedCode || !$type instanceof AnswerBlock) {
                continue;
            }
            $number = ($counts[$type->language()] ?? -1) + 1;
            $segment = $segmentOf($type, $block->getLiteral(), $number, $this->closed($block, $lines));
            if (!$segment instanceof TextSegment) {
                continue;
            }
            $counts[$type->language()] = $number;
            $this->addMarkdown($segments, $lines, $next, (int) $block->getStartLine() - 1, $definitions);
            $segments[] = $segment;
            $next = (int) $block->getEndLine() + 1;
        }
        $this->addMarkdown($segments, $lines, $next, \count($lines), $definitions);

        return $segments;
    }

    /**
     * The text's link reference definitions ("[1]: https://…"), written again: each Markdown piece is rendered on its
     * own, and a "[text][1]" in one piece must find its definition, wherever the whole text had it.
     */
    private function definitions(Document $document): string
    {
        $definitions = [];
        foreach ($document->getReferenceMap() as $reference) {
            $title = '' === $reference->getTitle() ? '' : ' "'.str_replace(['\\', '"'], ['\\\\', '\"'], $reference->getTitle()).'"';
            $definitions[] = '['.$reference->getLabel().']: <'.str_replace(['<', '>'], ['%3C', '%3E'], $reference->getDestination()).'>'.$title;
        }

        return implode("\n", $definitions);
    }

    /**
     * Whether the block ends on its closing fence: an unclosed block runs to the end of the text (a cut answer).
     *
     * @param list<string> $lines
     */
    private function closed(FencedCode $block, array $lines): bool
    {
        $end = $block->getEndLine();
        if (null === $end || $end <= ($block->getStartLine() ?? $end)) {
            return false;
        }
        $fence = preg_quote($block->getChar(), '/');

        return 1 === preg_match('/^ {0,3}'.$fence.'{'.$block->getLength().',}[ \t]*$/', $lines[$end - 1] ?? '');
    }

    /**
     * Adds lines [$from, $to] as a Markdown segment, unless they are blank, after the text's reference definitions
     * (first: as in the whole text, the first definition of a label wins).
     *
     * @param list<TextSegment> $segments
     * @param list<string>      $lines
     */
    private function addMarkdown(array &$segments, array $lines, int $from, int $to, string $definitions): void
    {
        $text = implode("\n", \array_slice($lines, $from - 1, max(0, $to - $from + 1)));
        if ('' !== trim($text)) {
            $segments[] = new TextSegment('' === $definitions ? $text : $definitions."\n\n".$text);
        }
    }
}
