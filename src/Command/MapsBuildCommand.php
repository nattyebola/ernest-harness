<?php

declare(strict_types=1);

namespace App\Command;

use App\Map\Atlas;
use App\Map\AtlasBuilder;
use App\Map\Layer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Builds the atlas of the ```map blocks (data/natural-earth/, committed) from Natural Earth's GeoJSON files, pinned to
 * one release and checked against their hashes. Only needed to change the atlas: the built files are in the repository.
 *
 * The sources are not downloaded here (no HTTP client in the harness's dependencies): the error lists the URLs.
 * Needs memory (the 1:10m provinces are 39 MB of JSON): `php -d memory_limit=1G bin/console app:maps:build`.
 */
#[AsCommand(name: 'app:maps:build', description: 'Builds the map atlas (data/natural-earth/) from Natural Earth GeoJSON files')]
final readonly class MapsBuildCommand
{
    /** Natural Earth vector, tag v5.1.2 (2022-05-13): public domain. */
    public const string RELEASE = 'v5.1.2';

    private const string COMMIT = 'f1890d9f152c896d250a77557a5751a93d494776';

    /** SHA-256 of each source file of that release. */
    private const array SOURCES = [
        'ne_10m_admin_0_countries.geojson' => '239eec57ac17f100a11e2536cffc56752c318b50ae765b0918ff7aab4ce8f255',
        'ne_50m_admin_0_countries.geojson' => '3e458fc036ad0a66411f2c1e6cac49c5d7bfb81cb1123bc513b22511a2b7fdeb',
        'ne_110m_admin_0_countries.geojson' => '6866c877d39cba9c357620878839b336d569f8c662d3cfab4cb1dbe2d39c977f',
        'ne_10m_admin_1_states_provinces.geojson' => '22d0e3ad85eb3e27f17cabf8ba2d50e554fbc27a87796ff891d958185da62fb5',
        'ne_10m_lakes.geojson' => '2d036f53dedec578001c5c30c2959ee7d4eebc1306900fa4367c49929ec8f2d9',
        'ne_50m_lakes.geojson' => 'd350b75978b26fe839b797c2c529b2fb8f47fb3983c03f4964e36d5df9378a52',
        'ne_110m_lakes.geojson' => 'eb02ecc86c82004fccbf979058bfabbbd6c2d07968c7844d38eb1c9152d2ffc9',
        'ne_10m_rivers_lake_centerlines.geojson' => 'bb854a900ecbd3b408df46d5e16e3e0f974ba55993f9d8b5c26e855273c0905a',
        'ne_50m_rivers_lake_centerlines.geojson' => 'f286e0ce978fde999ca2d7a78c764be08542e19b63cded52b05c12d5173ccc51',
        'ne_110m_rivers_lake_centerlines.geojson' => '55aa4497405afc07cdc931b7fbe062c4d6693ba2a550c0d24899953f5d507c8d',
        'ne_10m_geography_marine_polys.geojson' => '53f865e8ffa966cdd402145c82c5cd14ee7ce974cd0eb9a3f59f03a4cfd2d66c',
        'ne_10m_geography_regions_polys.geojson' => 'b7b26e50ea917d3696aec87f932def2bf5f890f5770e441d59c162c6f4c92a77',
        'ne_10m_geography_regions_elevation_points.geojson' => 'f98a16867867146ec4146d6d4b18c823eeedb2825947de666116cf9a4e3f43cb',
        'ne_10m_populated_places.geojson' => '9b8e3de09048ef00dfc70357dbb9fa324493f214b5e0ae4daf1aa79a8d10116b',
    ];

    public function __construct(
        private AtlasBuilder $builder,
        private Filesystem $filesystem,
        #[Autowire(param: 'kernel.project_dir')] private string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Directory holding the Natural Earth GeoJSON files (default: var/natural-earth/<release>)')] ?string $source = null,
    ): int {
        $source ??= $this->projectDir.'/var/natural-earth/'.self::RELEASE;

        $problems = [];
        foreach (self::SOURCES as $file => $sha256) {
            $path = $source.'/'.$file;
            if (!$this->filesystem->exists($path)) {
                $problems[] = \sprintf('missing %s: https://raw.githubusercontent.com/nvkelso/natural-earth-vector/%s/geojson/%s', $file, self::COMMIT, $file);
            } elseif (!hash_equals($sha256, hash('sha256', $this->filesystem->readFile($path)))) {
                $problems[] = \sprintf('%s is not the file of Natural Earth %s (SHA-256 differs)', $file, self::RELEASE);
            }
        }
        if ([] !== $problems) {
            $io->error(array_merge(['The sources are not ready, in '.$source.':'], $problems));

            return Command::FAILURE;
        }

        $target = $this->projectDir.'/'.Atlas::DIRECTORY;
        $this->filesystem->remove($target);
        $rows = [];
        foreach (Layer::cases() as $layer) {
            foreach ($layer->scales() as $scale) {
                $bytes = $this->builder->build($layer, $scale, $source.'/'.$layer->source($scale), $target.'/'.$layer->file($scale));
                $rows[] = [$layer->value, $scale->value, number_format($bytes / 1024, 0, '.', ' ').' KB'];
            }
        }
        $this->filesystem->dumpFile($target.'/VERSION', self::RELEASE."\n");

        $io->table(['Layer', 'Scale', 'Size'], $rows);
        $io->success('Atlas built in '.Atlas::DIRECTORY.'/.');

        return Command::SUCCESS;
    }
}
