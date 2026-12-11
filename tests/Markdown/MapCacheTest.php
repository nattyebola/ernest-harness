<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Block\MapBlock;
use App\Tests\Isolation\TestValkey;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where a drawn map is kept, and for how long: the only cache pool that grows with use must not outlive a day.
 */
final class MapCacheTest extends KernelTestCase
{
    public function testADrawnMapIsKeptADayInValkey(): void
    {
        self::bootKernel();
        $view = self::getContainer()->get(MapBlock::class)->read("frame: France\npoint: Paris");

        self::assertTrue($view->drawable());
        $keys = $this->mapKeys();
        self::assertCount(1, $keys);
        $ttl = TestValkey::connection()->ttl($keys[0]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(86400 - 60, $ttl);
        self::assertLessThanOrEqual(86400, $ttl);
    }

    /** @return list<string> */
    private function mapKeys(): array
    {
        $keys = [];
        $cursor = null;
        do {
            $batch = TestValkey::connection()->scan($cursor, '*map.*');
            if (\is_array($batch)) {
                array_push($keys, ...array_map(strval(...), $batch));
            }
        } while (0 !== $cursor && null !== $cursor);

        return $keys;
    }
}
