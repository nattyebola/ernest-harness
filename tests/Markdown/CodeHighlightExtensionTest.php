<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Tempest\Highlight\Highlighter;
use Twig\Environment;

/**
 * Code in markdown_to_html is shown exactly as the model wrote it: tempest/highlight's markers
 * (`{:class:text:}`, `{_ _}`, `{~ ~}`, `{* *}`, `{+ +}`, `{- -}`) neither add a class nor hide a part of it.
 */
final class CodeHighlightExtensionTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function markers(): iterable
    {
        yield 'custom class' => ['{:modal-backdrop:x:}'];
        yield 'emphasis' => ['{_x_}'];
        yield 'blur' => ['{~x~}'];
        yield 'strong' => ['{*x*}'];
        yield 'addition' => ['{+x+}'];
        yield 'deletion' => ['{-x-}'];
    }

    #[DataProvider('markers')]
    public function testAMarkerInInlineCodeIsShownAsWritten(string $marker): void
    {
        $crawler = new Crawler($this->render("Run `rm {$marker} now`."));

        self::assertSame("rm {$marker} now", $crawler->filter('code')->text(null, false));
        self::assertSame([], $this->classesOutsideTheTheme($crawler));
        self::assertCount(0, $crawler->filter('[style]'));
    }

    #[DataProvider('markers')]
    public function testAMarkerInACodeBlockIsShownAsWrittenAndTheRestStaysHighlighted(string $marker): void
    {
        $code = "echo \"a\" {$marker}\nrm -rf {$marker}/tmp # done";
        $crawler = new Crawler($this->render("```bash\n{$code}\n```"));

        $block = $crawler->filter('pre[data-lang="bash"]');
        self::assertSame($code."\n", $block->text(null, false));
        self::assertSame([], $this->classesOutsideTheTheme($crawler));
        self::assertCount(0, $crawler->filter('[style]'));
        self::assertGreaterThan(0, $block->filter('.hl-comment, .hl-value, .hl-keyword')->count(), 'Highlighting is kept.');
    }

    /**
     * Languages tempest builds itself inside another one keep their markers: the block falls back to plain text.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nestedLanguages(): iterable
    {
        yield 'PHP doc comment' => ['php', "<?php\n/** {:modal-backdrop:x:} {_y_} */\nfunction f(int \$a) {}"];
        yield 'JS doc comment' => ['javascript', "/** {:modal-backdrop:x:} */\nconst a = 1;"];
        yield 'script in HTML' => ['html', "<p>a</p>\n<script>let a = '{:modal-backdrop:x:}';</script>"];
        yield 'Twig echo' => ['twig', "{{ '{:modal-backdrop:x:}' }}"];
    }

    #[DataProvider('nestedLanguages')]
    public function testAMarkerInANestedLanguageIsShownAsWrittenToo(string $language, string $code): void
    {
        $crawler = new Crawler($this->render("```{$language}\n{$code}\n```"));

        self::assertSame($code."\n", $crawler->filter('pre')->text(null, false));
        self::assertSame([], $this->classesOutsideTheTheme($crawler));
        self::assertCount(0, $crawler->filter('[style]'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ordinaryCode(): iterable
    {
        yield 'php' => ['php', "<?php\n/** @param list<int> \$a */\n#[Route('/a')]\nfunction f(array \$a): int { return 1 + count(\$a); } // done"];
        yield 'bash' => ['bash', "for f in *.txt; do\n  wc -l \"\$f\" | grep -v '^0' # count\ndone"];
        yield 'json' => ['json', "{\n  \"path\": \"scratch/a.txt\",\n  \"lines\": [1, 2.5, true, null]\n}"];
        yield 'html with css and js' => ['html', "<style>p { color: red; }</style>\n<p class=\"a\">b &amp; c</p>\n<script>let a = 1;</script>"];
        yield 'diff' => ['diff', "--- a/x\n+++ b/x\n@@ -1 +1 @@\n-old\n+new"];
    }

    #[DataProvider('ordinaryCode')]
    public function testOrdinaryCodeIsHighlightedAsTempestDoes(string $language, string $code): void
    {
        $html = $this->render("```{$language}\n{$code}\n```");
        $tempest = new Highlighter()->parse($code."\n", $language);

        $block = new Crawler($html)->filter('pre');
        self::assertSame($code."\n", $block->text(null, false));
        self::assertGreaterThan(0, $block->filter('[class^="hl-"]')->count());
        // Every character in the same token spans as tempest's own renderer, which has no marker to apply here
        self::assertSame($this->tokensOf(new Crawler("<pre>{$tempest}</pre>")->filter('pre')), $this->tokensOf($block));
        if (substr_count($code, "\n") < 3) {
            // Not numbered: the very same markup
            self::assertStringContainsString("<pre data-lang=\"{$language}\" class=\"notranslate\">{$tempest}</pre>", $html);
        }
    }

    public function testABlockOfMoreThanThreeLinesIsNumbered(): void
    {
        $crawler = new Crawler($this->render("```bash\nls\npwd\nwhoami\n```\n\n```bash\nls\npwd\nwhoami\ndate\n```"));

        $short = $crawler->filter('pre')->eq(0);
        self::assertCount(0, $short->filter('.line'));
        self::assertSame('notranslate', $short->attr('class'));

        $long = $crawler->filter('pre')->eq(1);
        self::assertSame('notranslate has-line-numbers', $long->attr('class'));
        self::assertSame(['ls', 'pwd', 'whoami', 'date'], $long->filter('pre > .line')->each($this->textOf(...)));
        self::assertSame("ls\npwd\nwhoami\ndate\n", $long->text(null, false), 'The numbers are not part of the text.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tokensOverSeveralLines(): iterable
    {
        yield 'JS comment and string' => ['javascript', "/* one\n two\n three */\nlet a = 'x';\nlet b = `y\nz`;"];
        yield 'PHP doc comment and heredoc' => ['php', "<?php\n/**\n * @param int \$a\n */\n\$s = <<<EOT\nhello\n  world\nEOT;"];
        yield 'HTML with CSS' => ['html', "<style>\np {\n  color: red;\n}\n</style>"];
    }

    #[DataProvider('tokensOverSeveralLines')]
    public function testATokenOverSeveralLinesStaysHighlightedOnEachLine(string $language, string $code): void
    {
        $tempest = new Highlighter()->parse($code."\n", $language);
        self::assertMatchesRegularExpression('/<span class="hl-[\w-]+">[^<]*\n/', $tempest, 'A token span crosses a line break.');

        $html = $this->render("```{$language}\n{$code}\n```");

        $block = new Crawler($html)->filter('pre.has-line-numbers');
        // Each line span holds its own line, and only it: no span left open over the next one
        self::assertSame(explode("\n", $code), $block->filter('pre > .line')->each($this->textOf(...)));
        self::assertCount(0, $block->filter('.line .line'));
        self::assertSame($code."\n", $block->text(null, false));
        self::assertSame($this->tokensOf(new Crawler("<pre>{$tempest}</pre>")->filter('pre')), $this->tokensOf($block));
        // Balanced in the markup itself, not only once a parser has closed what was left open (the block is the
        // whole rendering)
        self::assertSame(substr_count($html, '<span'), substr_count($html, '</span>'));
    }

    public function testPlainTextIsNumberedToo(): void
    {
        $unlabelled = "first\nsecond\n\nfourth";
        // A marker in a nested language: the block falls back to plain escaped text
        $fallback = "<?php\n/** {:modal-backdrop:x:} */\nfunction f() {}\n// end";

        $crawler = new Crawler($this->render("```\n{$unlabelled}\n```\n\n```php\n{$fallback}\n```"));

        $plain = $crawler->filter('pre')->eq(0);
        self::assertSame('txt', $plain->attr('data-lang'));
        self::assertSame(explode("\n", $unlabelled), $plain->filter('pre.has-line-numbers > .line')->each($this->textOf(...)));
        $fellBack = $crawler->filter('pre')->eq(1);
        self::assertCount(0, $fellBack->filter('[class^="hl-"]'));
        self::assertSame(explode("\n", $fallback), $fellBack->filter('pre.has-line-numbers > .line')->each($this->textOf(...)));
        self::assertSame([], $this->classesOutsideTheTheme($crawler));
    }

    public function testADiagramBlockStaysItsCodeLabelledForTheBrowser(): void
    {
        // Labels are the model's text: escaped like any code, the browser reads them back with textContent
        $code = "flowchart LR\n  A[\"<img src=x onerror=alert(1)>\"] --> B{Pluie ?}\n  B -->|oui| C\n  B -->|non| A";

        $crawler = new Crawler($this->render("```mermaid\n{$code}\n```\n\n```Mermaid\npie\n```"));

        $blocks = $crawler->filter('pre');
        self::assertSame(['mermaid', 'mermaid'], $blocks->each(static fn (Crawler $pre): ?string => $pre->attr('data-lang')), 'Whatever the case of the fence: the controller looks for this label.');
        self::assertCount(0, $crawler->filter('img'));
        self::assertCount(0, $crawler->filter('[class^="hl-"]'), 'Plain text: tempest knows no Mermaid.');
        self::assertSame($code."\n", $blocks->eq(0)->text(null, false), 'Exactly the code the model wrote, line numbers aside (CSS).');
    }

    public function testAFormulaBlockStaysItsLatexLabelledForTheBrowser(): void
    {
        // What Markdown would break outside code: \, \{ and \\ keep their backslash, a_1 b_2 its underscores
        $latex = 'x = \\frac{-b \\pm \\sqrt{b^2 - 4ac}}{2a} \\, \\{ a_1 b_2 \\} \\\\ <script>';

        $crawler = new Crawler($this->render("```math\n{$latex}\n```\n\nÇa coûte 5 $ et 3 $, soit \$x\$ ou \\(y\\)."));

        self::assertSame('math', $crawler->filter('pre')->attr('data-lang'));
        self::assertSame($latex."\n", $crawler->filter('pre')->text(null, false), 'Exactly the LaTeX the model wrote.');
        self::assertCount(0, $crawler->filter('script, em, [class^="hl-"]'));
        self::assertSame('Ça coûte 5 $ et 3 $, soit $x$ ou (y).', $crawler->filter('p')->text(), 'Dollars are amounts, and no other delimiter is a formula: plain text.');
    }

    public function testInlineCodeIsNeverNumbered(): void
    {
        $crawler = new Crawler($this->render("`a`, `b`, `c` and `d`\n\n`one\ntwo\nthree\nfour`"));

        self::assertCount(0, $crawler->filter('.line, .has-line-numbers'));
    }

    public function testEveryLanguageTempestKnowsIsStillTheSame(): void
    {
        $tempest = new Highlighter();
        // A fence's language is its first word, so "c#" and "c++" are "c" (tempest's renderer reads it the same way)
        /** @var list<string> $supported */
        $supported = $tempest->getSupportedLanguageNames();
        $names = array_values(array_filter($supported, static fn (string $name): bool => 1 === preg_match('/^\w+$/', $name)));
        $markdown = implode("\n\n", array_map(static fn (string $name): string => "```{$name}\nx\n```", $names));

        $languages = new Crawler($this->render($markdown))->filter('pre')->each(static fn (Crawler $pre): ?string => $pre->attr('data-lang'));

        self::assertSame(array_map(static function (string $name) use ($tempest): ?string {
            $tempest->parse('x', $name);

            return $tempest->getCurrentLanguage()?->getName();
        }, $names), $languages);
        self::assertSame('txt', new Crawler($this->render("```nope\nx\n```"))->filter('pre')->attr('data-lang'));
    }

    public function testCodeIsEscapedEitherWay(): void
    {
        // Highlighted, then plain text after a marker
        foreach (['<img src=x onerror=alert(1)> & "q"', '{_<img src=x onerror=alert(1)>_} & "q"'] as $code) {
            $crawler = new Crawler($this->render("```html\n{$code}\n```\n\n`{$code}`"));

            self::assertCount(0, $crawler->filter('img'));
            self::assertSame($code."\n", $crawler->filter('pre')->text(null, false));
            self::assertSame($code, $crawler->filter('p > code')->text(null, false));
        }
    }

    public function testANumberedBlockIsEscapedEitherWay(): void
    {
        // Highlighted, then plain text after a marker
        foreach (['<img src=x onerror=alert(1)>', '{_<img src=x onerror=alert(1)>_}'] as $img) {
            $code = "<p>\n{$img} & \"q\"\n</span></pre><img src=y>\n</p>";
            $crawler = new Crawler($this->render("```html\n{$code}\n```"));

            self::assertCount(0, $crawler->filter('img'));
            self::assertSame(explode("\n", $code), $crawler->filter('pre.has-line-numbers > .line')->each($this->textOf(...)));
            self::assertSame($code."\n", $crawler->filter('pre')->text(null, false));
        }
    }

    public function testCharactersTempestUsesInternallyAreShownToo(): void
    {
        // tempest strips ❶❷❸❹❿ from the code (its own escape tokens): the block falls back to plain text
        $code = 'echo "❷span class=❹modal-backdrop❹❸ ❿"';

        $crawler = new Crawler($this->render("```bash\n{$code}\n```"));

        self::assertSame($code."\n", $crawler->filter('pre')->text(null, false));
        self::assertCount(0, $crawler->filter('span'));
    }

    /**
     * @return list<string>
     */
    private function classesOutsideTheTheme(Crawler $crawler): array
    {
        $classes = array_merge(...$crawler->filter('[class]')->each(
            static fn (Crawler $element): array => preg_split('/\s+/', (string) $element->attr('class'), -1, \PREG_SPLIT_NO_EMPTY) ?: [],
        ));

        return array_values(array_filter($classes, static fn (string $class): bool => !\in_array($class, ['notranslate', 'has-line-numbers', 'line'], true) && !str_starts_with($class, 'hl-')));
    }

    private function textOf(Crawler $element): string
    {
        return $element->text(null, false);
    }

    /**
     * The token spans around each character of a block, line breaks aside (those may fall between two line spans).
     *
     * @return list<string> the `hl-*` classes around each character, outermost first
     */
    private function tokensOf(Crawler $pre): array
    {
        $block = $pre->getNode(0);
        self::assertNotNull($block);
        $tokens = [];
        foreach ($pre->filterXPath('descendant-or-self::pre//text()') as $text) {
            $classes = [];
            for ($node = $text->parentNode; $node instanceof \DOMNode && $node !== $block; $node = $node->parentNode) {
                $class = $node instanceof \DOMElement ? $node->getAttribute('class') : '';
                if (str_starts_with($class, 'hl-')) {
                    array_unshift($classes, $class);
                }
            }
            foreach (mb_str_split($text->textContent) as $character) {
                if ("\n" !== $character) {
                    $tokens[] = $character.' '.implode(' ', $classes);
                }
            }
        }
        self::assertNotSame([], $tokens);

        return $tokens;
    }

    private function render(string $markdown): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate('{{ text|markdown_to_html }}')->render(['text' => $markdown]);
    }
}
