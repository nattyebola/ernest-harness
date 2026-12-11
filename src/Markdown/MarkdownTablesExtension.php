<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationBuilderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * GitHub-style tables (`| a | b |`) in markdown_to_html: models write them all the time, core CommonMark leaves
 * them as plain text. Tables only, not the whole GithubFlavoredMarkdownExtension: its strikethrough takes a single
 * tilde, so "~5 Mo et ~3 Mo" (approximate sizes) would be struck through.
 *
 * Each table is wrapped in a Bootstrap .table-responsive div, so that a wide one scrolls inside its bubble. A keyboard
 * must reach that scroll too (WCAG 2.1.1): the wrapper is focusable (tabindex 0), and then a named region, so that a
 * screen reader says what got the focus. The name is translated when the table is rendered (the request's locale), not
 * when the Markdown environment is built (once per worker process), hence a renderer rather than the extension's
 * static "wrap" options.
 *
 * Configurable extension: its schema (table/…) must be declared, so the wrapper forwards configureSchema().
 */
#[AutoconfigureTag('twig.markdown.league_extension')]
final readonly class MarkdownTablesExtension implements ConfigurableExtensionInterface, NodeRendererInterface
{
    private TableExtension $tables;

    private TableRenderer $table;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
        $this->tables = new TableExtension();
        $this->table = new TableRenderer();
    }

    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        $this->tables->configureSchema($builder);
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $this->tables->register($environment);
        // Above TableExtension's own renderer (priority 0): the same table, in our wrapper.
        $environment->addRenderer(Table::class, $this, 10);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        if (!$node instanceof Table) {
            throw new \InvalidArgumentException('Registered for '.Table::class.' only, got '.$node::class.'.');
        }

        return new HtmlElement('div', [
            'class' => 'table-responsive position-relative',
            'tabindex' => '0',
            'role' => 'region',
            'aria-label' => $this->translator->trans('markdown.table'),
        ], $this->table->render($node, $childRenderer));
    }
}
