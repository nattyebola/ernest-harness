<?php

declare(strict_types=1);

namespace App\Wikipedia;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An article as the model reads it: the file written in scratch/wikipedia/ (a header that says where the text comes
 * from and under which licence, then the text), and the overview `wikipedia "Title"` prints alone (introduction and
 * sections), so that a long article does not fill the output budget of a command (15 % of the window). Both in the
 * turn's language (the `prompts` domain), the article in its own.
 *
 * The text is TextExtracts' plain text: sections are "== Title ==" lines. Sections left empty by the extraction
 * (references, external links, galleries: only markup) are dropped, with their headings.
 */
final readonly class WikipediaPage
{
    /** Characters of the introduction the overview shows at most, cut at a line. */
    public const int INTRO_LENGTH = 4000;

    private const string HEADING = '/^(={2,6}) *(.+?) *\1$/u';

    /** The text, empty sections dropped, blank lines collapsed. */
    public string $body;

    public function __construct(public WikipediaText $text)
    {
        $this->body = $this->withoutEmptySections($text->text);
    }

    /** What the file holds: where the text comes from, its licence, the day it was read, then the text. */
    public function content(\DateTimeImmutable $readOn, TranslatorInterface $translator): string
    {
        return $translator->trans('tool.wikipedia.file_header', [
            'title' => $this->text->article->title,
            'language' => $this->text->article->language,
            'url' => $this->text->url,
            'date' => $readOn->format('Y-m-d'),
        ], 'prompts')."\n\n".$this->body."\n";
    }

    /** What `wikipedia "Title"` alone prints: the source, the introduction, the sections and how to read one. */
    public function overview(string $path, TranslatorInterface $translator): string
    {
        $lines = [
            $translator->trans('tool.wikipedia.overview_source', [
                'language' => $this->text->article->language,
                'title' => $this->text->article->title,
                'url' => $this->text->url,
            ], 'prompts'),
            // The header of content() is 4 lines. A string: ICU would format the number by locale.
            $translator->trans('tool.wikipedia.overview_file', [
                'path' => $path,
                'lines' => (string) (4 + substr_count($this->body, "\n") + 1),
            ], 'prompts'),
            '',
            $this->intro(),
        ];
        $sections = $this->sections();
        if ([] !== $sections) {
            $lines[] = '';
            $lines[] = $translator->trans('tool.wikipedia.overview_sections', domain: 'prompts');
            foreach ($sections as [$level, $title]) {
                $lines[] = str_repeat('  ', $level - 1).'- '.$title;
            }
            // An example the model can copy as is: a title without quote nor regex character ("L'œuvre" would end the quotes).
            $example = $translator->trans('tool.wikipedia.example_section', domain: 'prompts');
            foreach ($sections as [$level, $title]) {
                if (1 === $level && 1 === preg_match('/^[\p{L}\p{N} ,-]+$/u', $title)) {
                    $example = $title;
                    break;
                }
            }
            $lines[] = '';
            $lines[] = $translator->trans('tool.wikipedia.overview_read', ['example' => $example, 'path' => $path], 'prompts');
        }

        return implode("\n", $lines);
    }

    /** The text before the first section, cut at a line past INTRO_LENGTH characters. */
    public function intro(): string
    {
        $intro = trim(preg_split('/^={2,6} /mu', $this->body, 2)[0] ?? '');
        if (mb_strlen($intro) <= self::INTRO_LENGTH) {
            return $intro;
        }
        $cut = mb_substr($intro, 0, self::INTRO_LENGTH);
        $newLine = mb_strrpos($cut, "\n");

        return rtrim(false === $newLine ? $cut : mb_substr($cut, 0, $newLine))."\n[…]";
    }

    /**
     * The sections, in order: their level (1 for "== Title ==") and their title.
     *
     * @return list<array{int, string}>
     */
    public function sections(): array
    {
        $sections = [];
        foreach (explode("\n", $this->body) as $line) {
            if (1 === preg_match(self::HEADING, $line, $match)) {
                $sections[] = [\strlen($match[1]) - 1, $match[2]];
            }
        }

        return $sections;
    }

    /**
     * The text without the sections that hold nothing (no line of text, no subsection that does), blank lines
     * collapsed to one.
     */
    private function withoutEmptySections(string $text): string
    {
        // Blocks: the introduction (level 0, never dropped), then one per heading, its heading first.
        $levels = [0];
        $blocks = [[]];
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            if (1 === preg_match(self::HEADING, $line, $match)) {
                $levels[] = \strlen($match[1]) - 1;
                $blocks[] = [$line];
                continue;
            }
            $blocks[\count($blocks) - 1][] = $line;
        }

        // From the end: a section is kept when it holds text, or when the next kept section is deeper (its subsection).
        $kept = [];
        $nextKeptLevel = 0;
        for ($i = \count($blocks) - 1; $i >= 0; --$i) {
            $level = $levels[$i];
            $hasText = '' !== trim(implode("\n", 0 === $level ? $blocks[$i] : \array_slice($blocks[$i], 1)));
            if (0 === $level || $hasText || $nextKeptLevel > $level) {
                array_unshift($kept, implode("\n", $blocks[$i]));
                $nextKeptLevel = $level;
            }
        }

        return trim((string) preg_replace("/\n[ \t]*(?:\n[ \t]*)+/", "\n\n", implode("\n", $kept)));
    }
}
