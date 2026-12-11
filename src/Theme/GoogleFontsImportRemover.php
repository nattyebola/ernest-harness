<?php

declare(strict_types=1);

namespace App\Theme;

use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\Compiler\AssetCompilerInterface;
use Symfony\Component\AssetMapper\MappedAsset;

/**
 * Removes the Google Fonts import of the Bootswatch themes (20 of 26 start with @import url(https://fonts.googleapis.com/…)):
 * otherwise every page would send the user's IP address to Google. Every theme names system fonts after its own, so the
 * page falls back to them.
 *
 * At compile time (AssetMapper, autoconfigured as a compiler, dev and asset-map:compile alike): the downloaded files in
 * assets/vendor/ stay as they are, an importmap:update cannot bring the import back.
 */
final readonly class GoogleFontsImportRemover implements AssetCompilerInterface
{
    // @import url(…), url("…") or "…", then its media queries if any, up to its semicolon. The URL itself holds
    // semicolons (family=Montserrat:wght@400;500;700): it ends at its closing parenthesis or quote, not at the first ";".
    private const string IMPORT = '~@import\s+(?:url\(\s*["\']?https?://fonts\.(?:googleapis|gstatic)\.com/[^)]*\)|(["\'])https?://fonts\.(?:googleapis|gstatic)\.com/.*?\1)[^;]*;~i';

    public function supports(MappedAsset $asset): bool
    {
        return str_starts_with($asset->logicalPath, Themes::VENDOR_PATH) && str_ends_with($asset->logicalPath, '.css');
    }

    public function compile(string $content, MappedAsset $asset, AssetMapperInterface $assetMapper): string
    {
        return (string) preg_replace(self::IMPORT, '', $content);
    }
}
