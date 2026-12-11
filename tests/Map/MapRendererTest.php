<?php

declare(strict_types=1);

namespace App\Tests\Map;

use App\Map\AnnotationKind;
use App\Map\Atlas;
use App\Map\LegendEntry;
use App\Map\MapRenderer;
use App\Map\MapRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Maps drawn on the committed atlas: a well-formed SVG that loads nothing, the annotations and their legend.
 */
final class MapRendererTest extends TestCase
{
    public function testAMapOfFranceShowsWhatTheBlockAsks(): void
    {
        $map = $this->render(<<<'MAP'
            title: Le Rhône
            frame: France
            point: Lyon | confluent
            point: Camargue (43.5, 4.6)
            line: Genève, Lyon, Atlantide, Arles (43.68, 4.63) | le Rhône
            highlight: Suisse, Bretagne | voisins
            MAP);

        $document = \Dom\XMLDocument::createFromString($map->svg, \LIBXML_NONET);
        self::assertSame('svg', $document->documentElement?->localName);
        self::assertSame('Le Rhône', $map->title);
        self::assertSame(['Atlantide'], $map->missing, 'Named under the map; the line goes on without it.');
        self::assertEquals([
            new LegendEntry(AnnotationKind::Highlight, 'voisins', color: '#d55e00'),
            new LegendEntry(AnnotationKind::Line, 'le Rhône', color: '#0072b2'),
            new LegendEntry(AnnotationKind::Point, 'Lyon', 'confluent', 1, '#b2182b'),
            new LegendEntry(AnnotationKind::Point, 'Camargue', null, 2, '#b2182b'),
        ], $map->legend);

        self::assertStringContainsString('>1</text>', $map->svg);
        self::assertStringContainsString('>2</text>', $map->svg);
        self::assertStringContainsString('>FRANCE</text>', $map->svg, 'Names of the background in French.');
        self::assertStringContainsString(' km</text>', $map->svg, 'A scale bar.');
        // Nothing outside the image: only links to its own shapes and arrowheads.
        self::assertDoesNotMatchRegularExpression('/(?:href|url\()\s*=?\s*"?(?!#)[a-z]/i', $map->svg);
        self::assertLessThan(150_000, \strlen($map->svg), 'Small enough to travel inside the page.');
    }

    /** A name given with its coordinates once is the same place when named alone elsewhere in the block. */
    public function testANameGivenWithItsCoordinatesKeepsThemInTheWholeBlock(): void
    {
        $map = $this->render(<<<'MAP'
            frame: world
            arrow: Palos, Guanahani, palos | aller et retour
            point: Palos (37.22, -6.90) | départ
            point: Guanahani (24.05, -74.52)
            MAP);

        self::assertSame([], $map->missing, 'Declared after the arrow, case and accents ignored: found.');
    }

    public function testTheWorldHasNoScaleBar(): void
    {
        $map = $this->render("frame: world\narrow: Séville, Rio de Janeiro | Magellan");

        self::assertStringNotContainsString(' km</text>', $map->svg, 'The scale changes across a world map.');
        self::assertStringContainsString('<marker', $map->svg, 'An arrowhead.');
        self::assertSame([], $map->missing);
    }

    /** A point at a pole: on the map, with the land around it (the frame's latitudes are clamped to ±85 there). */
    public function testAMapAtAPoleShowsTheLastDegreesBeforeIt(): void
    {
        foreach (['point: Pôle Nord (90, 0)', 'point: Pôle Sud (-89, 0)'] as $code) {
            $map = $this->render($code);

            self::assertSame('svg', \Dom\XMLDocument::createFromString($map->svg, \LIBXML_NONET)->documentElement?->localName, $code);
            self::assertGreaterThan(0, $map->height, $code);
            self::assertStringNotContainsString('NAN', $map->svg, $code);
            self::assertStringContainsString('>1</text>', $map->svg, $code);
            self::assertSame(1, preg_match('/<circle cx="([-\d.]+)" cy="([-\d.]+)"/', $map->svg, $marker), $code);
            self::assertGreaterThanOrEqual(0.0, (float) $marker[2], $code.': the marker is on the map.');
            self::assertLessThanOrEqual((float) $map->height, (float) $marker[2], $code.': the marker is on the map.');
        }
        self::assertMatchesRegularExpression('/<g fill="#f6f1e4"><use /', $this->render('point: Pôle Sud (-89, 0)')->svg, 'Antarctica is drawn.');
    }

    public function testACountryNamedTwiceIsDrawnOnce(): void
    {
        $once = $this->render('highlight: Suisse');
        $twice = $this->render('highlight: Suisse, Suisse, Suisse');

        self::assertSame(\strlen($once->svg), \strlen($twice->svg));
    }

    public function testNamesFollowTheLanguage(): void
    {
        $map = $this->render("frame: Italie\npoint: Rome", 'en');

        self::assertStringContainsString('>ITALY</text>', $map->svg);
    }

    private function render(string $code, string $locale = 'fr'): \App\Map\RenderedMap
    {
        $request = MapRequest::parse($code);
        self::assertNotNull($request);
        $atlas = new Atlas(new Filesystem(), \dirname(__DIR__, 2).'/'.Atlas::DIRECTORY);

        return new MapRenderer($atlas)->render($request, $locale);
    }
}
