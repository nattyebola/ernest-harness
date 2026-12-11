<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\RegexHelper;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * Renders a Markdown image as a link to it, never as an <img> (ImagesAsLinksExtension says why).
 */
final class ImageLinkRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    private ConfigurationInterface $config;

    public function __construct(private readonly IconRendererInterface $icons)
    {
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        Image::assertInstanceOf($node);
        \assert($node instanceof Image);

        $url = $node->getUrl();
        // Same rule as CommonMark's own links: no javascript:, vbscript:, file: or data: (other than images) href.
        $attributes = !$this->config->get('allow_unsafe_links') && RegexHelper::isLinkPotentiallyUnsafe($url)
            ? []
            : ['href' => $url, 'rel' => 'nofollow noopener noreferrer'];
        $attributes['class'] = 'markdown-image-link';
        // A Bootstrap tooltip, never a title attribute (TooltipTitlesExtension says why).
        if (null !== $node->getTitle() && '' !== $node->getTitle()) {
            $attributes['data-bs-toggle'] = 'tooltip';
            $attributes['data-bs-title'] = $node->getTitle();
        }
        // The alt text, rendered (escaped) like any inline content; the address when there is none.
        $label = $childRenderer->renderNodes($node->children());

        // Marked as an image by a decorative icon (aria-hidden, set by ux-icons): the label alone names the link.
        $icon = $this->icons->renderIcon('bi:image');

        return new HtmlElement('a', $attributes, $icon.('' !== $label ? $label : htmlspecialchars($url, \ENT_QUOTES)));
    }
}
