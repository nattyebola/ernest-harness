<?php

declare(strict_types=1);

namespace App\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Yaml;
use Symfony\UX\Icons\DependencyInjection\UXIconsExtension;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * Every icon is a Bootstrap Icon rendered by symfony/ux-icons (ux_icon('bi:…')), read
 * from the files locked in assets/icons/, never fetched from Iconify while a page renders (privacy), and
 * no hand-copied SVG left in the templates.
 */
final class IconsTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    /**
     * @return iterable<string, array{SplFileInfo}>
     */
    public static function templates(): iterable
    {
        foreach (new Finder()->files()->in(self::ROOT.'/templates')->name('*.twig') as $file) {
            yield $file->getRelativePathname() => [$file];
        }
    }

    #[DataProvider('templates')]
    public function testATemplateHasNoHandCopiedSvg(SplFileInfo $file): void
    {
        // The favicon is a data: URI (an emoji drawn as text), not markup of the page.
        $markup = str_replace('href="data:image/svg+xml,<svg', '', $file->getContents());
        self::assertDoesNotMatchRegularExpression('/<svg\b/i', $markup, "ux_icon('bi:…') instead: imported once into assets/icons/ (bin/console ux:icons:import).");
    }

    /**
     * Templates and PHP code (ImageLinkRenderer renders bi:image through the ux-icons renderer).
     *
     * @return iterable<string, array{SplFileInfo}>
     */
    public static function iconSources(): iterable
    {
        yield from self::templates();
        foreach (new Finder()->files()->in(self::ROOT.'/src')->name('*.php') as $file) {
            yield 'src/'.$file->getRelativePathname() => [$file];
        }
    }

    #[DataProvider('iconSources')]
    public function testEveryIconTheCodeNamesIsLockedLocally(SplFileInfo $file): void
    {
        preg_match_all('/[\'"]bi:([a-z0-9-]+)[\'"]/', $file->getContents(), $names);
        foreach ($names[1] as $name) {
            self::assertFileExists(self::ROOT.'/assets/icons/bi/'.$name.'.svg', "bin/console ux:icons:import bi:$name: in production, a missing icon renders nothing (ignore_not_found).");
        }
        $this->addToAssertionCount(1);
    }

    /**
     * The test above reads literal names: a name built at run time ('bi:' ~ name) or from another set would escape it,
     * and render nothing in production. A name may still come from a variable or a
     * condition, as long as every name it can be is written whole somewhere ('bi:…', checked above).
     */
    #[DataProvider('iconSources')]
    public function testEveryIconNameIsWrittenWholeFromBootstrapIcons(SplFileInfo $file): void
    {
        preg_match_all('/\b(?:ux_icon|renderIcon)\(([^,)]+)/', $file->getContents(), $calls);
        foreach ($calls[1] as $name) {
            self::assertStringNotContainsString('~', $name, "No name built by concatenation: write each 'bi:…' whole.");
            self::assertStringNotContainsString('.', preg_replace('/->\w+|::\w+/', '', $name) ?? $name, "No name built by concatenation: write each 'bi:…' whole.");
            preg_match_all('/[\'"]([^\'"]*)[\'"]/', $name, $literals);
            foreach ($literals[1] as $literal) {
                self::assertMatchesRegularExpression('/^bi:[a-z0-9-]+$/', $literal, 'Bootstrap Icons only.');
            }
        }
        $this->addToAssertionCount(1);
    }

    /**
     * The configuration as each environment merges it (config/packages/ux_icons.yaml, its when@ blocks): Iconify's API
     * is never asked for an icon a page renders. A rendering test could not tell: the test HTTP client answers
     * everything, and Iconify keeps its list of sets in the cache.
     */
    public function testNoIconIsFetchedWhileAPageRendersInAnyEnvironment(): void
    {
        /** @var array<string, array<string, mixed>> $yaml */
        $yaml = Yaml::parseFile(self::ROOT.'/config/packages/ux_icons.yaml');
        foreach (['dev', 'test', 'prod'] as $env) {
            $configs = [$yaml['ux_icons'] ?? [], $yaml['when@'.$env]['ux_icons'] ?? []];
            /** @var array{iconify: array{enabled: bool, on_demand: bool}} $config */
            $config = new Processor()->processConfiguration(new UXIconsExtension(), $configs);
            self::assertFalse($config['iconify']['enabled'] && $config['iconify']['on_demand'], "$env: iconify.on_demand is false.");
        }
        self::assertFileDoesNotExist(self::ROOT.'/config/packages/dev/ux_icons.yaml');
        self::assertFileDoesNotExist(self::ROOT.'/config/packages/prod/ux_icons.yaml');
        self::assertFileDoesNotExist(self::ROOT.'/config/packages/test/ux_icons.yaml');

        // An icon that is not in assets/icons/ is not found (an exception in dev and test, nothing in prod).
        $this->expectException(IconNotFoundException::class);
        self::getContainer()->get(IconRendererInterface::class)->renderIcon('bi:alarm');
    }

    /**
     * An icon's size follows the text size the reader chose in the browser: em or rem, never pixels. ux-icons' default
     * is 1em (config/packages/ux_icons.yaml).
     */
    #[DataProvider('templates')]
    public function testIconSizesFollowTheTextSize(SplFileInfo $file): void
    {
        preg_match_all('/\bux_icon\([^)]*\b(?:width|height):\s*([^,}]+)/', $file->getContents(), $sizes);
        foreach ($sizes[1] as $size) {
            self::assertMatchesRegularExpression('/^\'[0-9.]+r?em\'$/', trim($size), 'em or rem, never pixels.');
        }
        $this->addToAssertionCount(1);
    }

    /**
     * Icons rendered from PHP (renderIcon), which ux-icons' template finder misses, are warmed with the others.
     */
    public function testIconsRenderedFromPhpAreWarmedWithTheOthers(): void
    {
        // ux-icons' warming command, which goes through the same finders as the cache warmer.
        $tester = new CommandTester(new Application(self::bootKernel())->find('ux:icons:warm-cache'));
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $tester->assertCommandIsSuccessful();

        self::assertStringContainsString('Warmed icon bi:image.', $tester->getDisplay(), 'ImageLinkRenderer, PHP only.');
        self::assertStringContainsString('Warmed icon bi:volume-up.', $tester->getDisplay());
    }

    /**
     * The 🔊 pulses its two outer waves while a chunk is synthesized (app.css, .btn-listen.loading: the first two paths
     * of bi:volume-up). A new import that changed the order of its paths would make the speaker pulse instead.
     */
    public function testTheSpeakerIconStillDrawsItsOuterWavesFirst(): void
    {
        $svg = new \DOMDocument();
        self::assertTrue($svg->load(self::ROOT.'/assets/icons/bi/volume-up.svg'));
        $paths = [];
        foreach ($svg->getElementsByTagName('path') as $path) {
            $paths[] = $path->getAttribute('d');
        }

        self::assertCount(3, $paths, 'app.css: update .btn-listen.loading after a new import.');
        self::assertStringStartsWith('M11.536 14.01', $paths[0], 'The far wave first…');
        self::assertStringStartsWith('M10.121 12.596', $paths[1], '…then the middle one…');
        self::assertStringContainsString('M7 4', $paths[2], '…then the near wave and the speaker, which stays still.');
    }

    public function testTheLockedIconsAreDecorationInTheTextsColor(): void
    {
        $files = new Finder()->files()->in(self::ROOT.'/assets/icons/bi')->name('*.svg');
        self::assertTrue($files->hasResults());
        foreach ($files as $file) {
            self::assertStringNotContainsString('<title', $file->getContents(), $file->getFilename().': never a title (Everything through Bootstrap).');
            self::assertStringContainsString('currentColor', $file->getContents(), $file->getFilename().': drawn in the text\'s color.');
        }
    }
}
