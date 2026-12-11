<?php

declare(strict_types=1);

namespace App\Tests\Voice;

use App\Voice\Fillers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hesitations removed from a transcribed question (the "heuuu" go away), and nothing
 * else.
 */
final class FillersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function questions(): iterable
    {
        yield 'leading, with its comma' => ['Euh, quelle heure est-il ?', 'Quelle heure est-il ?'];
        yield 'drawn out, inside' => ['Je voudrais euuuh savoir… hmm combien font 3 fois 4', 'Je voudrais savoir… combien font 3 fois 4'];
        yield 'with its ellipsis' => ['Alors heu... on y va', 'Alors on y va'];
        yield 'English' => ['Bonjour, um, what is the time?', 'Bonjour, what is the time?'];
        yield 'a hesitation alone' => ['Heuuu.', ''];
        yield 'French spacing kept' => ['Tu es là ? Bon : on commence !', 'Tu es là ? Bon : on commence !'];
        yield 'words that start like one' => ['Le humérus de Hubert', 'Le humérus de Hubert'];
        yield 'bah and ben may be words' => ['Ben a dit bah', 'Ben a dit bah'];
    }

    #[DataProvider('questions')]
    public function testStrip(string $heard, string $kept): void
    {
        self::assertSame($kept, Fillers::strip($heard));
    }
}
