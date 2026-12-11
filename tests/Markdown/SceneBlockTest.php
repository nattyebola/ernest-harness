<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Block\SceneBlock;
use App\Markdown\Block\SceneView;
use App\Markdown\TextSegments;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * A ```scene block of a final answer: cut out of the text, shown as a stage the browser draws (scene_controller.js)
 * from the scene the server read, never from the model's text.
 */
final class SceneBlockTest extends KernelTestCase
{
    private const string MOVING = "```scene\ntitle: Une roue\ncylinder: Roue | size 1, 0.2 | rotate 90, 0, t*90\npoint: Valve | at cos(t), sin(t), 0\n```";

    public function testASceneIsCutOutOfTheAnswer(): void
    {
        $segments = new TextSegments(Blocks::all())->of("Voici :\n\n".self::MOVING."\n\nFin.");

        self::assertCount(3, $segments);
        self::assertSame(SceneBlock::LANGUAGE, $segments[1]->type?->language());
        $view = $segments[1]->block;
        self::assertInstanceOf(SceneView::class, $view);
        self::assertTrue($view->drawable());
        self::assertSame('Une roue', $view->scene?->title);
    }

    public function testTheBrowserReceivesTheSceneReadByTheServer(): void
    {
        $figure = $this->render(self::MOVING)->filter('figure.markdown-scene');

        self::assertSame('scene', $figure->attr('data-controller'));
        $scene = json_decode((string) $figure->attr('data-scene-scene-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($scene);
        self::assertTrue($scene['animated']);
        self::assertIsArray($scene['objects']);
        self::assertSame(['cylinder', 'point'], array_column($scene['objects'], 'shape'));
        self::assertSame(['Roue', 'Valve'], $figure->filter('.markdown-scene-legend li')->each(static fn (Crawler $item): string => $item->text()));
        self::assertCount(1, $figure->filter('[data-scene-target="play"]'), 'What moves waits for "Play".');
        $controls = new Crawler($figure->filter('template[data-scene-target="controls"]')->html());
        self::assertCount(1, $controls->filter('[data-move="left"] svg.bi'), 'Full screen buttons, an icon and a hidden name each.');
        self::assertCount(7, $controls->filter('[data-move]'));
        self::assertCount(1, $figure->filter('button[data-bs-target="#enlarge-modal"][data-action="scene#enlarge"]'));
        self::assertStringContainsString('cylinder: Roue', $figure->filter('.collapse')->text(), 'Its code under "Show the code".');
    }

    public function testAStillSceneHasNoPlayButton(): void
    {
        $figure = $this->render("```scene\nbox: Cube | size 1\n```")->filter('figure.markdown-scene');

        self::assertCount(0, $figure->filter('[data-scene-target="play"]'));
        self::assertCount(0, $figure->filter('[data-move="play"]'));
    }

    public function testAnUnreadableSceneIsShownAsCodeUnderANote(): void
    {
        $figure = $this->render("```scene\nring: Anneau | size 2\n```")->filter('figure.markdown-scene');

        self::assertNull($figure->attr('data-controller'));
        self::assertStringContainsString('ring: Anneau', $figure->filter('pre')->text());
    }

    private function render(string $markdown): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('chat/_segments.html.twig', ['text' => $markdown, 'prefix' => 'm1']));
    }
}
