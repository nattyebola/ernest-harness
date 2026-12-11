<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\AssetMapper\Path\PublicAssetsPathResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * The requests that get the site's Content Security Policy (nelmio_security.yaml, csp.request_matcher): every one but
 * AssetMapper's files (/assets/…), served by Symfony in dev and by Caddy, without any CSP, in prod. A worker runs under
 * its own script's policy: the wake word's detector (assets/microphone/wake_word_worker.js) loads a library that builds
 * functions with `new Function`, which the page's policy never allows.
 */
final readonly class NotAnAsset implements RequestMatcherInterface
{
    private string $prefix;

    public function __construct(
        #[Autowire(service: 'asset_mapper.public_assets_path_resolver')]
        PublicAssetsPathResolverInterface $publicPaths,
    ) {
        $this->prefix = $publicPaths->resolvePublicPath('');
    }

    public function matches(Request $request): bool
    {
        return !str_starts_with($request->getPathInfo(), $this->prefix);
    }
}
