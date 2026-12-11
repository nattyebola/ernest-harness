<?php

declare(strict_types=1);

namespace App\Tests\Map;

use App\Map\Atlas;
use App\Map\Gazetteer;
use App\Map\Layer;
use App\Map\OpenAtlas;
use App\Map\Place;
use App\Map\PlaceRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Places found by their name in the committed atlas (Natural Earth), offline.
 */
final class GazetteerTest extends TestCase
{
    /** Brazil's box, as a frame: west, south, east, north. */
    private const array BRAZIL = [-74.0, -34.0, -34.0, 5.5];

    private static ?Gazetteer $gazetteer = null;

    private static ?OpenAtlas $atlas = null;

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function places(): iterable
    {
        yield 'a city' => ['Lyon', 45.76, 4.83];
        yield 'a city in English' => ['London', 51.5, -0.12];
        yield 'a capital before a namesake' => ['Paris', 48.86, 2.35];
        yield 'accents and case ignored' => ['GENEVE', 46.2, 6.14];
        yield 'a country' => ['Italie', 42.5, 12.5];
        yield 'a country by its common name, not Natural Earth\'s formal one' => ['Chine', 32.0, 105.0];
        yield 'a country by an alias in English' => ['United States', 39.0, -98.0];
        yield 'a sea without its generic word' => ['Méditerranée', 34.5, 18.5];
        yield 'a range' => ['Alpes', 46.0, 10.0];
        yield 'a peak' => ['Mont Blanc', 45.83, 6.86];
    }

    #[DataProvider('places')]
    public function testAPlaceIsFoundByItsName(string $name, float $latitude, float $longitude): void
    {
        $place = $this->gazetteer()->find(new PlaceRef($name));

        self::assertNotNull($place);
        self::assertSame($name, $place->name, 'The legend keeps the words of the block.');
        self::assertEqualsWithDelta($latitude, $place->latitude, 3.5);
        self::assertEqualsWithDelta($longitude, $place->longitude, 6.0);
    }

    public function testCoordinatesWinOverTheAtlas(): void
    {
        $place = $this->gazetteer()->find(new PlaceRef('Lyon', 10.0, 20.0));

        self::assertSame([20.0, 10.0], [$place?->longitude, $place?->latitude]);
    }

    public function testAnUnknownPlaceIsNotFound(): void
    {
        self::assertNull($this->gazetteer()->find(new PlaceRef('Atlantide')));
    }

    public function testTheFrameTellsNamesakesApart(): void
    {
        self::assertEqualsWithDelta(13.2, $this->gazetteer()->find(new PlaceRef('Tripoli'))?->longitude, 0.1, 'Libya\'s capital first.');

        $lebanon = [35.0, 33.0, 37.0, 35.0];
        self::assertEqualsWithDelta(35.8, $this->gazetteer()->find(new PlaceRef('Tripoli'), $lebanon)?->longitude, 0.1, 'Tripoli in a map of Lebanon.');
    }

    public function testAFrenchRegionIsAllItsDepartements(): void
    {
        $place = $this->gazetteer()->find(new PlaceRef('Bretagne'));

        self::assertNotNull($place);
        self::assertCount(4, $place->features, 'Finistère, Côtes-d\'Armor, Morbihan, Ille-et-Vilaine.');
        foreach ($place->features as [$layer]) {
            self::assertSame(Layer::Provinces, $layer);
        }
    }

    public function testARiverIsAllItsPiecesWhateverTheirLanguage(): void
    {
        $place = $this->gazetteer()->find(new PlaceRef('Rhin'));

        self::assertNotNull($place);
        $names = [];
        foreach ($place->features as [$layer, $id]) {
            self::assertSame(Layer::Rivers, $layer);
            $names[] = $this->atlas()->layer(Layer::Rivers)->features[$id]['n']['local'] ?? null;
        }
        self::assertContains('Rhin', $names);
        self::assertContains('Rhein', $names, 'The German pieces of the same river.');
    }

    public function testAHighlightIsAShapeRatherThanACity(): void
    {
        [$saoPaulo, $amapa] = $this->gazetteer()->highlighted([new PlaceRef('São Paulo'), new PlaceRef('Amapá')], self::BRAZIL);

        self::assertSame([Layer::Provinces], $this->layers($saoPaulo), 'The state, not the city.');
        self::assertSame([Layer::Provinces], $this->layers($amapa), 'The state, not the town.');
        self::assertSame([], $this->gazetteer()->find(new PlaceRef('São Paulo'), self::BRAZIL)?->features, 'Elsewhere, still the city.');
    }

    public function testANameOfTwoKindsTakesTheKindOfItsLine(): void
    {
        $north = array_map(static fn (string $name): PlaceRef => new PlaceRef($name), ['Amazonas', 'Pará', 'Acre', 'Rondônia', 'Roraima', 'Amapá', 'Tocantins']);
        foreach ($this->gazetteer()->highlighted($north, self::BRAZIL) as $place) {
            self::assertSame([Layer::Provinces], $this->layers($place), $place?->name.' is a state, like the others of its line.');
        }

        $france = [-5.0, 41.0, 10.0, 51.5];
        $rivers = $this->gazetteer()->highlighted([new PlaceRef('Loire'), new PlaceRef('Seine'), new PlaceRef('Rhône')], $france);
        foreach ($rivers as $place) {
            self::assertSame([Layer::Rivers], $this->layers($place), $place?->name.' is a river, like the others of its line.');
        }

        [$alone] = $this->gazetteer()->highlighted([new PlaceRef('Loire')], $france);
        self::assertSame([Layer::Rivers], $this->layers($alone), 'Alone, the river.');

        [, $tie] = $this->gazetteer()->highlighted([new PlaceRef('France'), new PlaceRef('Loire')], $france);
        self::assertSame([Layer::Rivers], $this->layers($tie), 'A tie says nothing: the river.');
    }

    public function testFranceIsMainlandFranceWithCorsica(): void
    {
        $place = $this->gazetteer()->find(new PlaceRef('France'));

        self::assertNotNull($place);
        [$minLon, $minLat, $maxLon, $maxLat] = $place->box;
        self::assertGreaterThan(-6, $minLon, 'Not French Guiana.');
        self::assertLessThan(41.5, $minLat, 'Corsica.');
        self::assertGreaterThan(9.4, $maxLon, 'Corsica.');
        self::assertLessThan(52, $maxLat);
    }

    /**
     * The layers a place is drawn from, each once.
     *
     * @return list<Layer>
     */
    private function layers(?Place $place): array
    {
        self::assertNotNull($place);

        return array_values(array_unique(array_map(static fn (array $feature): Layer => $feature[0], $place->features), \SORT_REGULAR));
    }

    private function gazetteer(): Gazetteer
    {
        return self::$gazetteer ??= new Gazetteer($this->atlas());
    }

    private function atlas(): OpenAtlas
    {
        return self::$atlas ??= new OpenAtlas(new Atlas(new Filesystem(), \dirname(__DIR__, 2).'/'.Atlas::DIRECTORY));
    }
}
