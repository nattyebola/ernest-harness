<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\UX\Icons\IconFinderInterface;

/**
 * The icons PHP code renders itself (IconRendererInterface::renderIcon() in ImageLinkRenderer, ProfileType), which
 * ux-icons' own finder misses: it reads the templates only. Listed here, they are warmed with the others when the cache
 * is built (ux-icons' cache warmer, through the "ux_icons.finder" tag, autoconfigured) instead of on first rendering.
 */
final readonly class CodeIconFinder implements IconFinderInterface
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/src')]
        private string $sources,
    ) {
    }

    public function icons(): iterable
    {
        $names = [];
        foreach (new Finder()->files()->in($this->sources)->name('*.php') as $file) {
            preg_match_all('/\brenderIcon\(\s*[\'"](bi:[a-z0-9-]+)[\'"]/', $file->getContents(), $found);
            array_push($names, ...$found[1]);
        }

        return array_values(array_unique($names));
    }
}
