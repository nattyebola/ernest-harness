<?php

declare(strict_types=1);

namespace App\Tests\Map;

use App\Map\AnnotationKind;
use App\Map\MapFault;
use App\Map\MapProblem;
use App\Map\MapRequest;
use App\Map\PlaceRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A ```map block read as the model writes it: one instruction per line, places named or given by coordinates.
 */
final class MapRequestTest extends TestCase
{
    public function testABlockIsReadLineByLine(): void
    {
        $request = MapRequest::parse(<<<'MAP'
            title: Le cours du Rhône
            frame: France

            point: Lyon | là où la Saône le rejoint
            - point: Camargue (43.5, 4.6)
            line: Genève, Lyon, Arles (43.68, 4.63) | le Rhône
            arrow: Marseille, Lyon
            area: (45, 5), (46, 6), (44.5, 7)
            highlight: Suisse, Rhône | voisins
            MAP);

        self::assertNotNull($request);
        self::assertSame('Le cours du Rhône', $request->title);
        self::assertEquals([new PlaceRef('France')], $request->frame);
        self::assertSame(
            [AnnotationKind::Point, AnnotationKind::Point, AnnotationKind::Line, AnnotationKind::Arrow, AnnotationKind::Area, AnnotationKind::Highlight],
            array_map(static fn (\App\Map\Annotation $annotation): AnnotationKind => $annotation->kind, $request->annotations),
        );
        self::assertSame('là où la Saône le rejoint', $request->annotations[0]->label);
        self::assertEquals(new PlaceRef('Camargue', 43.5, 4.6), $request->annotations[1]->places[0], 'A list marker is tolerated.');
        self::assertEquals(
            [new PlaceRef('Genève'), new PlaceRef('Lyon'), new PlaceRef('Arles', 43.68, 4.63)],
            $request->annotations[2]->places,
            'The comma inside coordinates does not split the list.',
        );
        self::assertEquals(new PlaceRef('', 46.0, 6.0), $request->annotations[4]->places[1], 'Coordinates alone.');
        self::assertNull($request->annotations[3]->label);
    }

    /** A point is one place: a comma in its name does not make it two. */
    public function testAPointIsOnePlaceWhateverItsCommas(): void
    {
        $request = MapRequest::parse("point: La Gomera, Canaries (28.10, -17.11) | escale\nline: Lyon, Paris");

        self::assertNotNull($request);
        self::assertEquals([new PlaceRef('La Gomera, Canaries', 28.1, -17.11)], $request->annotations[0]->places);
        self::assertSame('escale', $request->annotations[0]->label);
        self::assertCount(2, $request->annotations[1]->places, 'A line still splits on commas.');
    }

    public function testTheWorldIsAnEmptyFrame(): void
    {
        self::assertSame([], MapRequest::parse('frame: world')?->frame);
        self::assertSame([], MapRequest::parse('frame: Monde')?->frame);
        self::assertNull(MapRequest::parse('point: Lyon')?->frame, 'No frame: what the annotations cover.');
    }

    /**
     * @return iterable<string, array{string, MapProblem}>
     */
    public static function unreadable(): iterable
    {
        yield 'an unknown key' => ["point: Lyon\ncity: Paris", new MapProblem(MapFault::UnknownKey, 'city: Paris')];
        yield 'a line without a key' => ["point: Lyon\nParis", new MapProblem(MapFault::NoKey, 'Paris')];
        yield 'a title without its colon' => ["title Le voyage\npoint: Lyon", new MapProblem(MapFault::NoKey, 'title Le voyage')];
        yield 'an empty value' => ['point:', new MapProblem(MapFault::Empty, 'point:')];
        yield 'a line with one place' => ['line: Lyon', new MapProblem(MapFault::TooFewPlaces, 'line: Lyon')];
        yield 'an area with two corners' => ['area: (45, 5), (46, 6)', new MapProblem(MapFault::TooFewPlaces, 'area: (45, 5), (46, 6)')];
        yield 'an area naming a region' => ['- area: Camargue | delta', new MapProblem(MapFault::TooFewPlaces, 'area: Camargue | delta')];
        yield 'a latitude out of range' => ['point: Nowhere (95, 4)', new MapProblem(MapFault::UnreadablePlace, 'point: Nowhere (95, 4)')];
        yield 'coordinates written another way' => ['line: Paris, Lyon (45°N 4°E)', new MapProblem(MapFault::UnreadablePlace, 'line: Paris, Lyon (45°N 4°E)')];
        yield 'nothing to draw' => ['title: Rien', new MapProblem(MapFault::Nothing)];
        yield 'too many points' => [str_repeat("point: Lyon\n", MapRequest::MAX_POINTS + 1), new MapProblem(MapFault::TooManyPoints)];
        yield 'too many lines' => [str_repeat("line: Lyon, Paris\n", MapRequest::MAX_SHAPES + 1), new MapProblem(MapFault::TooManyShapes)];
        yield 'too long' => ['point: '.str_repeat('a', MapRequest::MAX_BYTES), new MapProblem(MapFault::TooLong)];
        yield 'too many places highlighted' => [str_repeat('highlight: '.implode(', ', array_fill(0, 11, 'Russie'))."\n", 3), new MapProblem(MapFault::TooManyHighlighted)];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableBlockIsNotAMapAndSaysWhy(string $code, MapProblem $problem): void
    {
        self::assertNull(MapRequest::parse($code));
        self::assertEquals([$problem], MapRequest::problems($code), 'What the UndrawableMaps guard tells the model.');
    }

    public function testEveryLineAtFaultIsNamed(): void
    {
        self::assertEquals(
            [new MapProblem(MapFault::UnknownKey, 'city: Paris'), new MapProblem(MapFault::TooFewPlaces, 'line: Lyon')],
            MapRequest::problems("point: Lyon\ncity: Paris\nline: Lyon\npoint: Grenoble"),
        );
    }

    public function testAReadableBlockHasNoProblem(): void
    {
        self::assertSame([], MapRequest::problems("frame: France\npoint: Lyon"));
    }
}
