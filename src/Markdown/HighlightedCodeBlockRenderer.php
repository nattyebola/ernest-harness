<?php

declare(strict_types=1);

namespace App\Markdown;

use App\Markdown\Block\AnswerBlocks;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\Xml;
use Tempest\Highlight\Highlighter;

/**
 * A fenced code block highlighted by tempest/highlight, shown exactly as written.
 *
 * Same markup as tempest's own CodeBlockRenderer (`<pre data-lang="…" class="notranslate">`), without its gutter
 * (```php{10}: line numbers that are not part of the code). The highlighter's languages have no markers
 * (LanguageWithoutMarkers), but some nested languages are built by tempest itself and keep them (PHP and JS doc
 * comments, JS inside HTML, Twig tags), so the result is checked: only the theme's own `hl-*` spans, around exactly
 * the source text. Anything else is shown as plain escaped text.
 *
 * A block of more than 3 lines is numbered: each line in a `<span class="line">`, the
 * line breaks between them, and `has-line-numbers` on `<pre>`; app.css draws the numbers (a counter in `::before`),
 * so they are never part of the text a selection copies.
 */
final readonly class HighlightedCodeBlockRenderer implements NodeRendererInterface
{
    /** The classes tempest's CssTheme gives its token types (DynamicTokenType aside: that one is the markers'). */
    private const array TOKEN_CLASSES = [
        'hl-keyword', 'hl-operator', 'hl-type', 'hl-value', 'hl-variable', 'hl-property', 'hl-attribute',
        'hl-generic', 'hl-number', 'hl-literal', 'hl-comment', 'hl-injection',
        'hl-addition', 'hl-deletion', 'hl-diff-context',
    ];

    /** A block this short reads at a glance: no numbers. */
    private const int MAX_LINES_WITHOUT_NUMBERS = 3;

    /**
     * @param list<string> $drawnInBrowser languages of the blocks the browser draws (BrowserBlock), left as plain text
     */
    public function __construct(
        private Highlighter $highlighter,
        private array $drawnInBrowser,
    ) {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        FencedCode::assertInstanceOf($node);
        \assert($node instanceof FencedCode);

        // The first word of the info string, as tempest reads it ("php{10}" is php)
        preg_match('/^\w+/', $node->getInfoWords()[0] ?? '', $match);
        $code = $node->getLiteral();
        $label = AnswerBlocks::language($node);
        if (\in_array($label, $this->drawnInBrowser, true)) {
            // A Mermaid diagram or a LaTeX formula stays the code it is here (plain text for tempest); the browser
            // draws it once the bubble is final, finding it by this label (BrowserBlock: diagram_controller.js…)
            $highlighted = $this->highlighter->parse($code, 'txt');
            $language = $label;
        } else {
            $highlighted = $this->highlighter->parse($code, $match[0] ?? 'txt');
            // parse() made the language it resolved (alias or fallback) the current one
            $language = $this->highlighter->getCurrentLanguage()?->getName() ?? 'txt';
        }

        // Text and tags alternate: even indexes are text, odd ones tags
        $parts = $this->partsShowingExactly($highlighted, $code) ?? [Xml::escape($code)];
        $lines = $this->lines($parts);
        $endsWithLineBreak = str_ends_with($code, "\n");
        if ($endsWithLineBreak) {
            // What follows the last line break is no line: closing tags at most
            array_pop($lines);
        }

        $attributes = 'data-lang="'.Xml::escape($language).'" class="notranslate';
        if (\count($lines) <= self::MAX_LINES_WITHOUT_NUMBERS) {
            return '<pre '.$attributes.'">'.implode('', $parts).'</pre>';
        }

        $numbered = implode("\n", array_map(static fn (string $line): string => '<span class="line">'.$line.'</span>', $lines));

        return '<pre '.$attributes.' has-line-numbers">'.$numbered.($endsWithLineBreak ? "\n" : '').'</pre>';
    }

    /**
     * The highlighted HTML split into text and tags, if it is the code itself, escaped, inside nothing but balanced
     * token spans: no class of the author's choosing, no hidden part, no delimiter removed or replaced.
     *
     * @return list<string>|null
     */
    private function partsShowingExactly(string $html, string $code): ?array
    {
        $parts = preg_split('/(<[^>]*>)/', $html, -1, \PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) {
            return null;
        }

        $text = '';
        $depth = 0;
        foreach ($parts as $index => $part) {
            if (0 === $index % 2) {
                $text .= $part;
            } elseif ('</span>' === $part) {
                if (--$depth < 0) {
                    return null;
                }
            } elseif (1 === preg_match('/^<span class="([\w-]+)">$/', $part, $class) && \in_array($class[1], self::TOKEN_CLASSES, true)) {
                ++$depth;
            } else {
                return null;
            }
        }

        // The highlighter escapes the text once (& < > "), so decoding once gives the source back; its line breaks
        // stay line breaks (never `&#10;`), which lines() splits on
        $exact = 0 === $depth
            && html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8') === $code
            && substr_count($text, "\n") === substr_count($code, "\n");

        return $exact ? $parts : null;
    }

    /**
     * The HTML of each line, without its line break: a token span that crosses a line break (a comment, a string,
     * an injection) is closed at the end of the line and opened again at the start of the next, so that every line
     * is balanced on its own.
     *
     * @param list<string> $parts text at even indexes, the token spans' tags at odd ones
     *
     * @return non-empty-list<string>
     */
    private function lines(array $parts): array
    {
        $lines = [];
        $line = '';
        $open = [];
        foreach ($parts as $index => $part) {
            if (1 === $index % 2) {
                $line .= $part;
                if ('</span>' === $part) {
                    array_pop($open);
                } else {
                    $open[] = $part;
                }

                continue;
            }

            $pieces = explode("\n", $part);
            $line .= array_shift($pieces);
            foreach ($pieces as $piece) {
                $lines[] = $line.str_repeat('</span>', \count($open));
                $line = implode('', $open).$piece;
            }
        }
        $lines[] = $line;

        return $lines;
    }
}
