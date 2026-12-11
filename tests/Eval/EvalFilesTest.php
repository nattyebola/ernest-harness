<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\EvalLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every eval file of the project loads: a phrase renamed in the vocabulary, or a data directory moved, fails the QA
 * instead of the first trial of a series.
 */
final class EvalFilesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function files(): iterable
    {
        foreach (new Finder()->files()->in(\dirname(__DIR__, 2).'/evals')->depth(0)->name('*.feature')->sortByName() as $file) {
            yield $file->getFilename() => [$file->getPathname()];
        }
    }

    #[DataProvider('files')]
    public function testTheFileLoadsAndItsDataExists(string $file): void
    {
        $feature = self::getContainer()->get(EvalLoader::class)->load($file);

        self::assertNotSame([], $feature->scenarios);
        self::assertGreaterThanOrEqual(10, $feature->runs ?? 10, 'At least 10 runs: one run proves nothing.');
        foreach ($feature->scenarios as $scenario) {
            foreach ($scenario->steps as $step) {
                if ('files_from' === $step->key) {
                    self::assertDirectoryExists(\dirname(__DIR__, 2).'/evals/'.$step->arguments['directory']);
                }
                if ('ask_with_file' === $step->key) {
                    self::assertFileExists(\dirname(__DIR__, 2).'/evals/'.$step->arguments['file']);
                }
            }
        }
    }
}
