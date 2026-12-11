<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\Transcripts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranscriptsTest extends TestCase
{
    public function testASeriesHasItsOwnDirectory(): void
    {
        self::assertSame('/app/var/evals/qwen-1', new Transcripts('/app/var/evals')->directoryOf('qwen-1'));
        self::assertSame('/app/var/evals/qwen-1', new Transcripts('/app/var/evals')->directoryOf('../qwen-1'), 'Never above the evals\' directory.');
    }

    #[DataProvider('directoriesAbove')]
    public function testALabelNeverNamesTheEvalsDirectoryNorItsParent(string $label): void
    {
        // Deleting the series would remove every transcript, or var/ and its database.
        $this->expectException(\InvalidArgumentException::class);

        new Transcripts('/app/var/evals')->directoryOf($label);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function directoriesAbove(): iterable
    {
        yield ['.'];
        yield ['..'];
        yield [''];
    }
}
