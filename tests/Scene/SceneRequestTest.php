<?php

declare(strict_types=1);

namespace App\Tests\Scene;

use App\Scene\SceneFault;
use App\Scene\SceneObject;
use App\Scene\SceneProblem;
use App\Scene\SceneRequest;
use App\Scene\SceneShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A ```scene block read as the model writes it: one object per line, options after `|`.
 */
final class SceneRequestTest extends TestCase
{
    public function testABlockIsReadLineByLine(): void
    {
        $request = SceneRequest::parse(<<<'SCENE'
            title: La Terre et la Lune (distances réduites)

            sphere: Terre | size 2 | color royalblue | tilt 23 | spin 4
            - sphere: Lune | size 0.5 | color lightgray | orbit Terre 6 | period 12 | plane xy
            box: - | size 1, 0.8, 1 | at 0, 3 + sin(t), 0 | opacity 0.5
            cone: Pyramide | size 1, 2 | sides 4 | rotate 0, 45, 0
            tube: Trompe | through 0, 0, 0; 1, -1, 0; 1.2, -2, 0.1 | size 0.2
            arrow: v | from 0, 0, 0 | to 2, 3, 1 | color primary
            sphere: Saturne | size 1.3 | ring 1.7, 2.6 | glow
            SCENE);

        self::assertNotNull($request);
        self::assertSame('La Terre et la Lune (distances réduites)', $request->title);
        self::assertCount(7, $request->objects);
        [$earth, $moon, $box, $pyramid, $trunk, $vector, $saturn] = $request->objects;
        self::assertSame(SceneShape::Sphere, $earth->shape);
        self::assertSame(['2'], $earth->size);
        self::assertSame(23.0, $earth->tilt);
        self::assertSame(0, $moon->orbit, 'The orbit names the Earth, the first object.');
        self::assertSame(6.0, $moon->radius);
        self::assertSame('xy', $moon->plane);
        self::assertNull($box->name, 'A dash is no label.');
        self::assertSame(['0', '3 + sin(t)', '0'], $box->at);
        self::assertSame(4, $pyramid->sides);
        self::assertSame([[0.0, 0.0, 0.0], [1.0, -1.0, 0.0], [1.2, -2.0, 0.1]], $trunk->through);
        self::assertSame('primary', $vector->color, 'A colour of the theme.');
        self::assertSame([1.7, 2.6], $saturn->ring);
        self::assertTrue($saturn->glow);
        self::assertTrue($request->animated);
        self::assertSame(['Terre', 'Lune', 'Pyramide', 'Trompe', 'v', 'Saturne'], $request->names());
    }

    public function testAStillSceneIsNotAnimated(): void
    {
        $request = SceneRequest::parse("title: Un cube\nbox: Cube | size 2\nline: - | from -1, -1, -1 | to 1, 1, 1");

        self::assertNotNull($request);
        self::assertFalse($request->animated);
    }

    public function testAPeriodWithoutAnOrbitDoesNotMove(): void
    {
        $request = SceneRequest::parse('sphere: Soleil | size 3 | period 4');

        self::assertNotNull($request);
        self::assertFalse($request->animated);
    }

    public function testAnOrbitMayNameAnObjectWrittenLater(): void
    {
        $request = SceneRequest::parse("sphere: Lune | orbit Terre 6 | period 12\nsphere: Terre | size 2");

        self::assertNotNull($request);
        self::assertSame(1, $request->objects[0]->orbit);
    }

    /** A real answer named its nucleus « Noyau C (6 p⁺, 6 n) » and its electrons orbited « Noyau C ». */
    public function testAnOrbitNamesTheWholeLabel(): void
    {
        self::assertEquals(
            [new SceneProblem(SceneFault::UnknownName, 'sphere: e⁻ | orbit Noyau C 1.5 | period 3')],
            SceneRequest::problems("sphere: Noyau C (6 p⁺, 6 n) | size 0.6\nsphere: e⁻ | orbit Noyau C 1.5 | period 3"),
        );
    }

    /** A Watt governor: arms and balls carried by the spinning shaft, their opening a formula of t. */
    public function testAnObjectMayBeCarriedByAnother(): void
    {
        $request = SceneRequest::parse("line: Bras | on Arbre | from 0, 3, 0 | to 0.9 * sin(0.7 + 0.2 * sin(t)), 2, 0\nsphere: Boule | size 0.2 | on Arbre | at 0.9, 2, 0\ncylinder: Arbre | size 0.1, 4 | spin 3");

        self::assertNotNull($request);
        self::assertSame([2, 2, null], array_map(static fn (SceneObject $object): ?int => $object->on, $request->objects));
        self::assertTrue($request->animated);
        self::assertSame(
            '{"shape":"sphere","name":"Boule","at":["0.9","2","0"],"size":["0.2"],"on":2}',
            json_encode($request->objects[1], \JSON_THROW_ON_ERROR),
        );
    }

    /** The explosions of an engine: sent under it between two flashes, they crossed it, for want of a way to vanish. */
    public function testAnObjectMayExistForAWhileOnly(): void
    {
        $request = SceneRequest::parse("sphere: Explosion | size 0.5 | glow | during 1.33, 1.73, 8\nbox: Étape 2 | during 3, 6");

        self::assertNotNull($request);
        self::assertSame([1.33, 1.73, 8.0], $request->objects[0]->during);
        self::assertSame([3.0, 6.0], $request->objects[1]->during);
        self::assertTrue($request->animated, 'Nothing else moves: the scene still has a "Play" button.');
        self::assertStringContainsString('"during":[1.33,1.73,8]', json_encode($request, \JSON_THROW_ON_ERROR));
    }

    #[TestWith(['sphere: Cœur | size 1 + 0.2*sin(t)'])]
    #[TestWith(['box: Onde | size 1, max(0, sin(t)), 1'])]
    #[TestWith(['sphere: Éclair | opacity max(0, cos(pi*t/2))^10'])]
    public function testASizeOrAnOpacityMayBeAFormula(string $code): void
    {
        $request = SceneRequest::parse($code);

        self::assertNotNull($request);
        self::assertTrue($request->animated);
    }

    #[TestWith(['sphere: Saturne | size 1 | ring 1.3, 2.2'], 'around the sphere')]
    #[TestWith(['sphere: Saturne | size 1 | ring 0.8, 2.2'], 'starting inside it')]
    #[TestWith(['sphere: Saturne | size 1, 3, 1 | ring 1.3, 2.2'], 'around a tall sphere')]
    #[TestWith(['sphere: Saturne | size 3, 1, 1 | ring 1.3, 2.2'], 'out of its narrow side')]
    #[TestWith(['sphere: Bulle | size 3 | opacity 0.3 | ring 1, 2'], 'seen through it')]
    #[TestWith(['sphere: Saturne | size 2 + sin(t) | ring 1, 2'], 'hidden at times')]
    public function testARingThatShowsIsDrawn(string $code): void
    {
        self::assertSame([], SceneRequest::problems($code));
    }

    public function testACommaInsideNestedParenthesesBelongsToTheFormula(): void
    {
        $request = SceneRequest::parse('sphere: A | at max(0, sin(t)), max(1, (2)), 0');

        self::assertNotNull($request);
        self::assertSame(['max(0, sin(t))', 'max(1, (2))', '0'], $request->objects[0]->at);
    }

    public function testALongNameIsNamedAsCut(): void
    {
        $name = str_repeat('a', SceneRequest::MAX_NAME + 20);

        self::assertNotNull(SceneRequest::parse("sphere: {$name}\nsphere: B | orbit {$name} 2\nbox: C | on {$name}"));
    }

    public function testTheJsonHoldsOnlyWhatWasWritten(): void
    {
        $request = SceneRequest::parse("title: T\nsphere: Terre | size 2\nsphere: Lune | orbit Terre 6");

        self::assertNotNull($request);
        self::assertSame(
            '{"title":"T","objects":[{"shape":"sphere","name":"Terre","size":["2"]},{"shape":"sphere","name":"Lune","orbit":0,"radius":6}],"animated":false}',
            json_encode($request, \JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string, array{string, SceneFault, bool}> */
    public static function unreadable(): iterable
    {
        yield 'no key' => ['une sphère', SceneFault::NoKey, true];
        yield 'an invented shape (Saturn\'s ring)' => ["sphere: Saturne\nring: Anneau | ring 1.7, 2.6", SceneFault::UnknownShape, true];
        yield 'an unknown option' => ['sphere: Terre | radius 2', SceneFault::UnknownOption, true];
        yield 'a label before the shape' => ['Piston: box: piston | size 1', SceneFault::NameBeforeShape, true];
        yield 'a camera, removed from the format' => ['camera: 0, 2, 10', SceneFault::UnknownShape, true];
        yield 'two coordinates' => ['box: - | at 1, 2', SceneFault::BadValue, true];
        yield 'an unreadable formula' => ['box: - | at 1, 2, exp(t)', SceneFault::BadValue, true];
        yield 'a size of two for a sphere' => ['sphere: - | size 1, 2', SceneFault::BadValue, true];
        yield 'a size of zero' => ['box: - | size 0', SceneFault::BadValue, true];
        yield 'a size computed as zero' => ['box: - | size 1, 1-1, 1', SceneFault::BadValue, true];
        yield 'a size that is no number' => ['box: - | size 1/0', SceneFault::BadValue, true];
        yield 'an opacity above one' => ['box: - | opacity 2', SceneFault::BadValue, true];
        yield 'a formula as a tube\'s size' => ['tube: - | through 0, 0, 0; 1, 0, 0 | size 1 + sin(t)', SceneFault::BadValue, true];
        yield 'an unreadable opacity' => ['box: - | opacity half', SceneFault::BadValue, true];
        yield 'a window without an end' => ['box: - | during 2', SceneFault::BadValue, true];
        yield 'a window that ends before it starts' => ['box: - | during 3, 2', SceneFault::BadValue, true];
        yield 'a window longer than its repetition' => ['box: - | during 0, 3, 2', SceneFault::BadValue, true];
        yield 'a strobe' => ['sphere: - | during 0, 0.1, 0.2', SceneFault::BadValue, true];
        yield 'a colour as a function' => ['box: - | color rgb(1, 2, 3)', SceneFault::BadValue, true];
        yield 'an orbit without a radius' => ["sphere: Terre\nsphere: Lune | orbit Terre", SceneFault::BadValue, true];
        yield 'another plane' => ["sphere: Terre\nsphere: Lune | orbit Terre 6 | plane xw", SceneFault::BadValue, true];
        yield 'a line without its end' => ['line: - | from 0, 0, 0', SceneFault::MissingPoints, true];
        yield 'a tube through one point' => ['tube: - | through 0, 0, 0', SceneFault::MissingPoints, true];
        yield 'an orbit around nobody' => ['sphere: Lune | orbit Terre 6', SceneFault::UnknownName, true];
        yield 'an orbit around itself' => ['sphere: Lune | orbit Lune 6', SceneFault::UnknownName, true];
        yield 'two orbits around each other' => ["sphere: A | orbit B 2\nsphere: B | orbit A 2", SceneFault::UnknownName, false];
        yield 'carried by nobody' => ['box: Bras | on Robot', SceneFault::UnknownName, true];
        yield 'carried by itself' => ['box: Bras | on Bras', SceneFault::UnknownName, true];
        yield 'carried by each other' => ["box: A | on B\nbox: B | on A", SceneFault::UnknownName, false];
        yield 'carried by what it orbits' => ["sphere: A | on B\nsphere: B | orbit A 2", SceneFault::UnknownName, false];
        yield 'carried and orbiting' => ["sphere: A\nsphere: B\nsphere: C | on A | orbit B 2", SceneFault::CarriedOrbit, true];
        yield 'a ring inside its own sphere' => ["sphere: Saturne | size 1\nsphere: Anneau | on Saturne | size 2.2 | ring 1.3, 2.2", SceneFault::HiddenRing, true];
        yield 'a ring inside a sphere of the default size' => ['sphere: Saturne | ring 0.5, 0.9', SceneFault::HiddenRing, true];
        yield 'a ring inside a stretched sphere' => ['sphere: Saturne | size 3, 1, 3 | ring 2, 2.5', SceneFault::HiddenRing, true];
        yield 'nothing but a title' => ['title: Rien', SceneFault::Nothing, false];
        yield 'a size too large for JSON' => ['box: - | size 1'.str_repeat('0', 400), SceneFault::BadValue, true];
        yield 'a point too far' => ['box: - | at 20000, 0, 0', SceneFault::BadValue, true];
        yield 'an orbit too wide' => ["sphere: A\nsphere: B | orbit A 1".str_repeat('0', 400), SceneFault::BadValue, true];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableBlockSaysWhy(string $code, SceneFault $fault, bool $hasLine): void
    {
        $problems = SceneRequest::problems($code);

        self::assertCount(1, $problems);
        $problem = $problems[0];
        self::assertSame($fault, $problem->fault);
        self::assertSame($hasLine, null !== $problem->line);
        self::assertNull(SceneRequest::parse($code));
    }

    public function testLimits(): void
    {
        self::assertEquals([new SceneProblem(SceneFault::TooLong)], SceneRequest::problems(str_repeat('box: - | size 1'."\n", 2000)));
        self::assertEquals([new SceneProblem(SceneFault::TooManyObjects)], SceneRequest::problems(str_repeat("box: -\n", SceneRequest::MAX_OBJECTS + 1)));
    }

    /**
     * A pyramid of four invented shapes; told only of the first, a model fixed that one and kept the
     * others. Every line at fault is named, and an orbit around a line at fault is not a second mistake.
     */
    public function testEveryLineAtFaultIsNamed(): void
    {
        self::assertEquals(
            [
                new SceneProblem(SceneFault::UnknownShape, 'pyramid: Pyramide | size 1, 2'),
                new SceneProblem(SceneFault::UnknownShape, 'apex: Sommet | at 0, 2, 0'),
                new SceneProblem(SceneFault::BadValue, 'box: Base | at 0, 0'),
                new SceneProblem(SceneFault::UnknownName, 'sphere: Lune | orbit Terre 3'),
            ],
            SceneRequest::problems("title: Pyramide\npyramid: Pyramide | size 1, 2\napex: Sommet | at 0, 2, 0\nbox: Base | at 0, 0\npoint: P | orbit Pyramide 2\nsphere: Lune | orbit Terre 3"),
        );
        self::assertSame([], SceneRequest::problems('sphere: Terre | size 2'));
    }
}
