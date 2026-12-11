<?php

declare(strict_types=1);

namespace App\Markdown;

use App\Markdown\Block\AnswerBlocks;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Tempest\Highlight\Highlighter;
use Tempest\Highlight\Languages\Text\TextLanguage;

/**
 * Syntax highlighting of code blocks in markdown_to_html (agent answers, tool arguments).
 *
 * Server-side: same rendering live (Mercure) and on reload. The tag is read by twig/extra-bundle,
 * which adds every tagged extension to the CommonMark converter.
 *
 * Not tempest's own HighlightExtension: the code comes from the model, so it is always shown as
 * written (LanguageWithoutMarkers, HighlightedCodeBlockRenderer). Inline code keeps CommonMark's own renderer:
 * tempest only highlighted it after a `{language}` prefix it removed from the text.
 */
#[AutoconfigureTag('twig.markdown.league_extension')]
final readonly class CodeHighlightExtension implements ExtensionInterface
{
    public function __construct(private AnswerBlocks $blocks)
    {
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        // Above CommonMark's FencedCodeRenderer (priority 0): the first renderer that answers wins.
        $environment->addRenderer(FencedCode::class, new HighlightedCodeBlockRenderer($this->highlighter(), $this->blocks->languagesDrawnInBrowser()), 10);
    }

    /**
     * tempest's highlighter with every language it knows, each without markers.
     */
    private function highlighter(): Highlighter
    {
        $highlighter = new Highlighter(fallbackLanguage: new LanguageWithoutMarkers(new TextLanguage()));

        /** @var list<string> $names names and aliases (tempest's getter has no value type) */
        $names = $highlighter->getSupportedLanguageNames();
        foreach ($names as $name) {
            // No getter for a registered language: parse() makes the one it resolves the current one
            $highlighter->parse('', $name);
            $language = $highlighter->getCurrentLanguage();
            if ($language instanceof \Tempest\Highlight\Language && !$language instanceof LanguageWithoutMarkers) {
                // Registered under the same name and aliases, it replaces the original everywhere, nested lookups
                // by name included (CSS in HTML, PHP in Blade…)
                $highlighter->addLanguage(new LanguageWithoutMarkers($language));
            }
        }

        return $highlighter;
    }
}
