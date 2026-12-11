<?php

declare(strict_types=1);

namespace App\Voice;

use App\Markdown\Block\AnswerBlock;
use App\Markdown\Block\AnswerBlocks;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What is read aloud of an answer: its Markdown as sentences, without what does not
 * read (code, tables and formulas become a short translated sentence: "The code is on the screen."), then cut into
 * chunks of whole sentences of about CHUNK characters: the first one is heard after about a second, the next ones are
 * synthesized while it plays (speech_controller.js).
 *
 * A block the page shows as something other than code says what it is (AnswerBlock::spoken(): "a diagram", the
 * answers of a question). A formula is a ```math block; the rest is read as written:
 * Unicode maths ("12 × 7 = 84") and amounts in dollars alike.
 */
final readonly class SpokenText
{
    /** Characters of a chunk, roughly: whole sentences are added while the chunk stays below it. */
    public const int CHUNK = 300;

    /**
     * Raise it when a change alters what a bubble is read as (how the text is cut, said or translated): the browser
     * keeps each chunk a day under a URL carrying it (AccountSpeech::version()), and would mix old and new chunks.
     */
    public const int VERSION = 1;

    /** A sentence longer than this is cut between words (a list of paths, a sentence without a full stop). */
    private const int LONGEST_SENTENCE = 600;

    private MarkdownParser $parser;

    public function __construct(
        private TranslatorInterface $translator,
        private AnswerBlocks $answerBlocks,
    ) {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        // Tables only, as on the page (MarkdownTablesExtension).
        $environment->addExtension(new TableExtension());
        $this->parser = new MarkdownParser($environment);
    }

    /**
     * The chunks to read, in order; empty: nothing to read (an answer made of code only reads its sentence).
     *
     * @return list<string>
     */
    public function chunks(string $markdown): array
    {
        $chunks = [];
        $current = '';
        foreach ($this->sentences($markdown) as $sentence) {
            if ('' !== $current && mb_strlen($current) + 1 + mb_strlen($sentence) > self::CHUNK) {
                $chunks[] = $current;
                $current = '';
            }
            $current = '' === $current ? $sentence : $current.' '.$sentence;
        }
        if ('' !== $current) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function sentences(string $markdown): array
    {
        $sentences = [];
        foreach ($this->blocks($this->parser->parse($markdown)) as $block) {
            foreach (preg_split('/(?<=[.!?…])\s+/u', $block, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
                array_push($sentences, ...$this->cut($sentence));
            }
        }

        return $sentences;
    }

    /**
     * The text of each block, in order, ending like a sentence (a heading or a list item is a pause); a run of the
     * same replacement sentence (three code blocks in a row) is said once.
     *
     * @return list<string>
     */
    private function blocks(Node $node): array
    {
        $blocks = [];
        foreach ($node->children() as $child) {
            // A block the page shows as something other than code (a diagram, a figure…) says what it is
            $block = $child instanceof FencedCode ? $this->answerBlocks->of($child) : null;
            $said = match (true) {
                $child instanceof FencedCode && $block instanceof AnswerBlock => array_map(
                    fn (TranslatableInterface $sentence): string => $sentence->trans($this->translator),
                    $block->spoken($child->getLiteral()),
                ),
                $child instanceof FencedCode, $child instanceof IndentedCode => [$this->translator->trans('speech.code')],
                $child instanceof Table => [$this->translator->trans('speech.table')],
                $child instanceof Paragraph, $child instanceof Heading => [$this->inline($child)],
                $child instanceof ListBlock, $child instanceof ListItem, $child instanceof BlockQuote => $this->blocks($child),
                // HTML, thematic breaks: nothing to read.
                default => [],
            };
            foreach ($said as $text) {
                $text = $this->sentence($text);
                if ('' !== $text && $text !== ($blocks[array_key_last($blocks) ?? -1] ?? null)) {
                    $blocks[] = $text;
                }
            }
        }

        return $blocks;
    }

    private function inline(Node $node): string
    {
        $text = '';
        foreach ($node->children() as $child) {
            $text .= match (true) {
                $child instanceof Text, $child instanceof Code => $child->getLiteral(),
                $child instanceof Newline => ' ',
                $child instanceof HtmlInline => '',
                // A bare address in a link reads as one too: said as "a link".
                $child instanceof Link && $this->inline($child) === $child->getUrl() => $this->translator->trans('speech.link'),
                // Link text, image description, emphasis: their words.
                $child instanceof Link, $child instanceof Image => $this->inline($child),
                default => $this->inline($child),
            };
        }

        return $text;
    }

    /**
     * Blanks folded, addresses said as short words, a final full stop when the text has none.
     */
    private function sentence(string $text): string
    {
        $text = preg_replace('~https?://\S+~u', $this->translator->trans('speech.link'), $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        // A replacement ending the text ("a link, on the screen,") ends it like a sentence, not on a comma.
        $text = rtrim($text, ' ,;');
        if ('' === $text || '' === trim($text, " \t.,;:!?…-–—*•")) {
            return '';
        }

        return preg_match('/[.!?…:]$/u', $text) ? $text : $text.'.';
    }

    /**
     * @return list<string> the sentence, cut between words when it is too long to be one chunk
     */
    private function cut(string $sentence): array
    {
        if (mb_strlen($sentence) <= self::LONGEST_SENTENCE) {
            return [$sentence];
        }
        $parts = [];
        $current = '';
        foreach (explode(' ', $sentence) as $word) {
            if ('' !== $current && mb_strlen($current) + 1 + mb_strlen($word) > self::CHUNK) {
                $parts[] = $current;
                $current = '';
            }
            $current = '' === $current ? $word : $current.' '.$word;
        }
        $parts[] = $current;

        return $parts;
    }
}
