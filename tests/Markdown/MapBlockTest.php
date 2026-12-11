<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Block\MapBlock;
use App\Markdown\Block\MapView;
use App\Markdown\TextSegments;
use PHPUnit\Framework\TestCase;

/**
 * A ```map block of a final answer: cut out of the text and drawn.
 */
final class MapBlockTest extends TestCase
{
    public function testAMapIsCutOutOfTheAnswer(): void
    {
        $segments = new TextSegments(Blocks::all())->of("Voici :\n\n```map\npoint: Lyon\n```\n\nFin.");

        self::assertCount(3, $segments);
        self::assertSame(MapBlock::LANGUAGE, $segments[1]->type?->language());
        $map = $segments[1]->block;
        self::assertInstanceOf(MapView::class, $map);
        self::assertTrue($map->drawable());
        self::assertStringStartsWith('data:image/svg+xml;base64,', (string) $map->src);
        self::assertSame(640, $map->width);
        self::assertGreaterThan(300, $map->height);
    }

    public function testAnUnreadableMapIsCutOutWithoutAnImage(): void
    {
        $segments = new TextSegments(Blocks::all())->of("```map\nville: Lyon\n```");

        self::assertCount(1, $segments);
        self::assertEquals(new MapView(), $segments[0]->block, 'Its code is shown under a note (chat/_map.html.twig).');
    }
}
