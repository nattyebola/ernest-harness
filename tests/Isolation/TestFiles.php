<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Gives every test its own files, in RAM: the workspace, the eval transcripts and the voice files, under /dev/shm (a
 * tmpfs in the php container), deleted when the test ends.
 *
 * Tests share nothing on disk, so they can run in parallel (paratest: each process has its own pid) and in any order.
 * The database is not here: each process has its own (TestDatabase), each test a transaction rolled back at its end.
 */
final class TestFiles
{
    public const string ROOT = '/dev/shm/harness-tests';

    private static ?string $current = null;
    private static int $count = 0;

    /**
     * Creates the test's files and points the kernel to them (read when a kernel boots, i.e. once per test).
     */
    public static function start(): void
    {
        self::finish();

        $directory = self::ROOT.'/'.getmypid().'-'.++self::$count;
        new Filesystem()->mkdir([$directory.'/workspace', $directory.'/evals', $directory.'/voice']);
        self::$current = $directory;

        self::setEnvironment('WORKSPACE_DIR', $directory.'/workspace');
        self::setEnvironment('TEST_FILES_DIR', $directory);
    }

    /**
     * The running test's directory (workspace/, evals/, voice/).
     */
    public static function directory(): string
    {
        return self::$current ?? throw new \LogicException('No test is running.');
    }

    /**
     * Deletes the files of the test that ran last, if any.
     */
    public static function finish(): void
    {
        if (null === self::$current) {
            return;
        }

        new Filesystem()->remove(self::$current);
        self::$current = null;
    }

    private static function setEnvironment(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }
}
