<?php

declare(strict_types=1);

namespace App\Map;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The atlas built by app:maps:build from Natural Earth (data/natural-earth/, committed): opens a layer at a scale.
 * Holds nothing between calls (long-running workers): a map opens what it needs, and its drawing is cached (MapBlock).
 *
 * @phpstan-import-type Feature from AtlasLayer
 */
final readonly class Atlas
{
    public const string DIRECTORY = 'data/natural-earth';

    public function __construct(
        private Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%/'.self::DIRECTORY)] private string $directory,
    ) {
    }

    public function layer(Layer $layer, Scale $scale): AtlasLayer
    {
        $file = $this->directory.'/'.$layer->file($scale);
        $index = json_decode($this->filesystem->readFile($file.'.json'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($index) && \is_array($index['f'] ?? null));
        /** @var list<Feature> $features */
        $features = $index['f'];

        return new AtlasLayer($layer, $features, Geometry::Point === $layer->geometry() ? null : $file.'.bin', $this->filesystem);
    }

    /** The release the atlas was built from, part of a drawing's cache key. */
    public function version(): string
    {
        return trim($this->filesystem->readFile($this->directory.'/VERSION'));
    }
}
