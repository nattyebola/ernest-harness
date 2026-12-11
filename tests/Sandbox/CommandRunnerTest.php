<?php

declare(strict_types=1);

namespace App\Tests\Sandbox;

use App\Sandbox\CommandRunner;
use PHPUnit\Framework\TestCase;

/**
 * Real execution (the GNU tools of the php image are enough): no shell, bounded time and size, extra inputs, watch.
 */
final class CommandRunnerTest extends TestCase
{
    public function testArgumentsAreNeverInterpretedByAShell(): void
    {
        $result = new CommandRunner()->run(['echo', '$(id) ; rm -rf / | x > y'], sys_get_temp_dir());

        self::assertSame(0, $result->exitCode);
        self::assertSame("\$(id) ; rm -rf / | x > y\n", $result->stdout);
    }

    public function testAnEndlessCommandIsKilled(): void
    {
        $start = microtime(true);
        $result = new CommandRunner(timeout: 0.5)->run(['sleep', '30'], sys_get_temp_dir());

        self::assertTrue($result->timedOut);
        self::assertLessThan(3, microtime(true) - $start);
    }

    public function testAHugeOutputIsTruncated(): void
    {
        $result = new CommandRunner(maxBytes: 1000)->run(['yes'], sys_get_temp_dir());

        self::assertTrue($result->truncated);
        self::assertLessThanOrEqual(1000, \strlen($result->stdout));
    }

    public function testExitCodeAndErrorsAreReported(): void
    {
        $result = new CommandRunner()->run(['cat', 'absent.txt'], sys_get_temp_dir());

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('absent.txt', $result->stderr);
    }

    public function testExtraInputsAreReadFromTheirFileDescriptors(): void
    {
        // bwrap reads its arguments (fd 3) and its seccomp filter (fd 4) that way.
        $result = new CommandRunner()->run(['sh', '-c', 'cat <&3; cat <&4'], sys_get_temp_dir(), [3 => "trois\n", 4 => "quatre\n"]);

        self::assertSame("trois\nquatre\n", $result->stdout);
    }

    public function testTheWatchCanStopTheCommand(): void
    {
        $checks = 0;
        $start = microtime(true);
        $result = new CommandRunner()->run(['sleep', '30'], sys_get_temp_dir(), [], static function () use (&$checks): ?string {
            return ++$checks >= 2 ? 'reason' : null;
        }, 0.1);

        self::assertSame('reason', $result->stoppedBy);
        self::assertFalse($result->timedOut);
        self::assertSame(-1, $result->exitCode);
        self::assertSame(2, $checks);
        self::assertLessThan(3, microtime(true) - $start);
    }
}
