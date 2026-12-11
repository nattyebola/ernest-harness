<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every block type an answer may hold (AnswerBlock), by language: the one place that lists them, for the page
 * (TextSegments, HighlightedCodeBlockRenderer, AnswerBlocksExtension) and the voice (SpokenText).
 */
final readonly class AnswerBlocks
{
    /**
     * The opening fence of a block and its language, as CommonMark reads it: up to 3 spaces, then 3 backticks or tildes
     * or more, then the first word of the info string (any case).
     */
    private const string OPENING_FENCE = '/^ {0,3}(?:`{3,}|~{3,})[ \t]*(\w+)/m';

    /** @var array<string, AnswerBlock> by language */
    private array $blocks;

    /**
     * @param iterable<AnswerBlock> $blocks
     */
    public function __construct(#[AutowireIterator(AnswerBlock::TAG)] iterable $blocks)
    {
        $byLanguage = [];
        foreach ($blocks as $block) {
            $byLanguage[$block->language()] = $block;
        }
        $this->blocks = $byLanguage;
    }

    /**
     * Whether a Markdown text holds a block of this language. Cheap (no parsing): a fence inside another block counts
     * too, which only costs a controller that finds nothing, or a TextSegments parse that cuts nothing.
     */
    public static function holds(?string $markdown, string $language): bool
    {
        return \in_array($language, self::fenced($markdown), true);
    }

    /** The language of a fenced block as written: the first word of its info string, lower case ("php{10}" is php). */
    public static function language(FencedCode $block): string
    {
        return 1 === preg_match('/^\w+/', $block->getInfoWords()[0] ?? '', $match) ? strtolower($match[0]) : '';
    }

    /**
     * @return list<string> the languages of every block type, in the order of their tag
     */
    public function languages(): array
    {
        return array_keys($this->blocks);
    }

    /**
     * @return list<string> the languages of the blocks the browser draws
     */
    public function languagesDrawnInBrowser(): array
    {
        return array_keys(array_filter($this->blocks, static fn (AnswerBlock $block): bool => $block instanceof BrowserBlock));
    }

    /** The type of a fenced block, if it is one. */
    public function of(FencedCode $block): ?AnswerBlock
    {
        return $this->blocks[self::language($block)] ?? null;
    }

    /** The type of a block the server shows, if this language is one. */
    public function shownByServer(string $language): ?ServerBlock
    {
        $block = $this->blocks[$language] ?? null;

        return $block instanceof ServerBlock ? $block : null;
    }

    /** Whether a text holds a block of any of these types (TextSegments has something to cut out). Cheap, see holds(). */
    public function holdsAny(?string $markdown): bool
    {
        return array_any(self::fenced($markdown), fn (string $language): bool => isset($this->blocks[$language]));
    }

    /**
     * The types of the blocks a text holds that the browser draws, ordered by controller. Cheap, see holds().
     *
     * @return list<BrowserBlock>
     */
    public function drawnInBrowser(?string $markdown): array
    {
        $drawn = [];
        foreach (self::fenced($markdown) as $language) {
            $block = $this->blocks[$language] ?? null;
            if ($block instanceof BrowserBlock) {
                $drawn[$block->controller()] = $block;
            }
        }
        ksort($drawn);

        return array_values($drawn);
    }

    /**
     * The languages of a text's opening fences, lower case, each once.
     *
     * @return list<string>
     */
    private static function fenced(?string $markdown): array
    {
        if (null === $markdown || !preg_match_all(self::OPENING_FENCE, $markdown, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map(strtolower(...), $matches[1])));
    }
}
