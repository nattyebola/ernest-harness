<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\EvalData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An eval file only names data of evals/, whatever it writes.
 */
final class EvalDataTest extends TestCase
{
    public function testAPathIsReadFromEvalsWithOrWithoutItsPrefix(): void
    {
        $evals = \dirname(__DIR__, 2).'/evals';
        $data = new EvalData($evals);

        self::assertSame($evals.'/donnees/kermesse', $data->directory('donnees/kermesse'));
        self::assertSame($evals.'/donnees/kermesse', $data->directory('evals/donnees/kermesse'));
        self::assertSame($evals.'/donnees/kermesse/ventes.csv', $data->file('donnees/kermesse/ventes.csv'));
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsRefused(string $method, string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($name);

        'file' === $method ? new EvalData(\dirname(__DIR__, 2).'/evals')->file($name) : new EvalData(\dirname(__DIR__, 2).'/evals')->directory($name);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'a directory outside' => ['directory', '../docs'];
        yield 'a file outside' => ['file', '../composer.json'];
        yield 'a file as a directory' => ['directory', 'donnees/kermesse/ventes.csv'];
        yield 'a directory as a file' => ['file', 'donnees/kermesse'];
        yield 'nothing there' => ['file', 'donnees/absent.csv'];
    }
}
