<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationBuilderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Links written by the model (or pasted in a question) that lead to another site.
 *
 * league/commonmark's own ExternalLinkExtension gives them rel="nofollow noopener noreferrer" (options in
 * config/packages/twig_extra.yaml, key external_link). Every link with a host is external: the model never sees the
 * site's address, and the Markdown environment is built once per process, so the request's host cannot be its
 * configuration; relative links have no host and stay as they are.
 *
 * Then the host is written in plain text right after the link, "(example.org)": a link's text can hide where it
 * leads (a prompt injection would send the user's data away in its query), and a phone has no hover to show the
 * address. In ASCII (punycode), as the browser will ask for it: a look-alike Unicode host cannot pass for another.
 * Images are links too (ImageLinkRenderer), with their own rel, and are left alone.
 *
 * Configurable extension: its schema (external_link/…) must be declared, so the wrapper forwards configureSchema().
 */
#[AutoconfigureTag('twig.markdown.league_extension')]
final readonly class ExternalLinksExtension implements ConfigurableExtensionInterface, NodeRendererInterface
{
    private ExternalLinkExtension $externalLinks;

    public function __construct()
    {
        $this->externalLinks = new ExternalLinkExtension();
    }

    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        $this->externalLinks->configureSchema($builder);
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $this->externalLinks->register($environment);
        // After ExternalLinkProcessor (priority -50), which marks the links it finds external.
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if (!$node instanceof Link || true !== $node->data->get('external', false) || null === ($host = self::hostOf($node->getUrl()))) {
                    continue;
                }
                $node->insertAfter(new LinkHost($host));
                $node->insertAfter(new Text(' '));
            }
        }, -60);
        $environment->addRenderer(LinkHost::class, $this);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        if (!$node instanceof LinkHost) {
            throw new \InvalidArgumentException('Registered for '.LinkHost::class.' only, got '.$node::class.'.');
        }

        return new HtmlElement('span', ['class' => 'markdown-link-host'], '('.htmlspecialchars($node->host, \ENT_QUOTES).')');
    }

    /**
     * The host a browser would go to, read like ExternalLinkProcessor::getHost() (private there): any number of
     * slashes or backslashes after a special scheme, characters the browser ignores removed.
     */
    private static function hostOf(string $url): ?string
    {
        $url = str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20"));
        if (1 === preg_match('~^(?:(?:https?|ftp|wss?):|(?=[/\\\\]{2}))~i', $url, $matches)) {
            $url = '//'.ltrim(strtr(substr($url, \strlen($matches[0])), '\\', '/'), '/');
        }
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return null;
        }
        // The browser decodes "ex%41mple.com" and asks for the ASCII form of a Unicode host.
        $host = rawurldecode($host);
        $ascii = idn_to_ascii($host, \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);

        return strtolower(false !== $ascii ? $ascii : $host);
    }
}
