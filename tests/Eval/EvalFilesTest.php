<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\EvalLoader;
use App\Eval\EvalScenario;
use App\Eval\EvalStepCall;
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
                if (\in_array($step->key, ['files_from', 'library_from'], true)) {
                    self::assertDirectoryExists(\dirname(__DIR__, 2).'/evals/'.$step->arguments['directory']);
                }
                if (\in_array($step->key, ['ask_with_file', 'additions_from'], true)) {
                    self::assertFileExists(\dirname(__DIR__, 2).'/evals/'.$step->arguments['file']);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frenchFiles(): iterable
    {
        foreach (self::files() as $name => [$path]) {
            if (!str_ends_with($name, '.en.feature')) {
                yield $name => [$path];
            }
        }
    }

    /**
     * The English twin measures the same thing for an English account: same scenarios in the same order, same phrases
     * step by step. Arguments may differ (questions translated, "4,20" written "4.20").
     */
    #[DataProvider('frenchFiles')]
    public function testEveryEvalHasAnEnglishTwinWithTheSameSteps(string $file): void
    {
        $english = substr($file, 0, -\strlen('.feature')).'.en.feature';
        self::assertFileExists($english, 'Every eval has an English version.');

        $loader = self::getContainer()->get(EvalLoader::class);
        $steps = static fn (string $path): array => array_map(
            static fn (EvalScenario $scenario): array => array_map(static fn (EvalStepCall $step): string => $step->key, $scenario->steps),
            $loader->load($path)->scenarios,
        );

        self::assertSame('fr', $loader->load($file)->language);
        self::assertSame('en', $loader->load($english)->language);
        self::assertSame($steps($file), $steps($english));
    }
}
