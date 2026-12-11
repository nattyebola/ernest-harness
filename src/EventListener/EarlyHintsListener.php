<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Twig\ThemeExtension;
use Symfony\Component\Asset\Packages;
use Symfony\Component\AssetMapper\ImportMap\ImportMapGenerator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireMethodOf;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\WebLink\Link;

use function Symfony\Component\String\u;

/**
 * Early Hints (103): before a page is built, tells the browser which stylesheets and modules it will need, so
 * that it fetches them while the server works (session, database, Live Components).
 *
 * The page's own render-blocking files only: the account's Bootswatch theme (theme_stylesheets(), as base.html.twig
 * links it) and what importmap('app') preloads (its stylesheets, the entry point and its eager imports). Browsers
 * read a 103 on navigations only (Sec-Fetch-Dest: document), and over HTTP/2 or HTTP/3: FrankenPHP sends it, through
 * a proxy too (compose.proxy.yaml). Sent by Symfony's own sendEarlyHints() (AbstractController's, as a service:
 * ControllerHelper); under the CLI (tests, console) PHP cannot send one and it does nothing.
 */
final readonly class EarlyHintsListener
{
    private const string ENTRY_POINT = 'app';

    /**
     * @param \Closure(list<Link>): Response $sendEarlyHints
     */
    public function __construct(
        private ThemeExtension $theme,
        private Packages $packages,
        #[Autowire(service: 'asset_mapper.importmap.generator')]
        private ImportMapGenerator $importMap,
        #[AutowireMethodOf('controller.helper')]
        private \Closure $sendEarlyHints,
    ) {
    }

    /**
     * Priority 7: after the firewall (8), which knows the account and so its theme; before the controller.
     */
    #[AsEventListener(priority: 7)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->isNavigation($event->getRequest())) {
            return;
        }

        ($this->sendEarlyHints)($this->links());

        // PHP copies a 103's headers into the final response (RFC 8297 allows it). There, Chrome reads the
        // modulepreload links before the page's import map, fails to resolve "bootstrap" and no module runs: Stimulus,
        // Turbo and Live dead on every full page load. The hints belong to the 103 only.
        // Native call: no Symfony component removes a header PHP already holds.
        header_remove('Link');
    }

    /**
     * @return list<Link>
     */
    public function links(): array
    {
        $links = [];
        foreach ($this->theme->stylesheets() as $stylesheet) {
            // The default theme is two stylesheets, one per color scheme: the browser fetches the one its media matches.
            $links[] = new Link(Link::REL_PRELOAD, $this->packages->getUrl($stylesheet['path']))
                ->withAttribute('as', 'style')
                ->withAttribute('media', $stylesheet['media']);
        }

        foreach ($this->importMap->getImportMapData([self::ENTRY_POINT]) as $entry) {
            if (!($entry['preload'] ?? false)) {
                continue;
            }

            // Paths as ImportMapRenderer writes them in the page, or the browser would fetch the file twice.
            $url = $this->packages->getUrl(u($entry['path'])->trimStart('/')->toString());
            if ('css' === $entry['type']) {
                $links[] = new Link(Link::REL_PRELOAD, $url)->withAttribute('as', 'style');
            } elseif ('js' === $entry['type']) {
                $links[] = new Link(Link::REL_MODULEPRELOAD, $url);
            }
        }

        return $links;
    }

    /**
     * A page the browser navigates to, not a fetch (Turbo Drive, Live Components) nor an image or a download link
     * followed from a script.
     */
    private function isNavigation(Request $request): bool
    {
        return $request->isMethod('GET') && 'document' === $request->headers->get('Sec-Fetch-Dest');
    }
}
