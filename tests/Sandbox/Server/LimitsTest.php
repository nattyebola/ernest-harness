<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use App\Sandbox\Jail;
use PHPUnit\Framework\Attributes\Group;

/**
 * Time, memory, processes and output: a runaway command is stopped, and the sandbox survives it.
 */
#[Group('sandbox')]
final class LimitsTest extends SandboxTestCase
{
    public function testATimeoutKillsTheWholeJail(): void
    {
        $result = $this->bash('(sleep 3; echo late > scratch/late.txt) & sleep 20', ['timeout' => 1]);

        self::assertTrue($result['timed_out']);
        self::assertSame(-1, $result['exit_code']);
        sleep(4);
        self::assertFileDoesNotExist($this->scratch.'/late.txt');
    }

    public function testBackgroundProcessesDieWithTheCommand(): void
    {
        $result = $this->bash('(sleep 2; echo late > scratch/late.txt) & echo started');

        self::assertSame("started\n", $result['stdout']);
        sleep(3);
        self::assertFileDoesNotExist($this->scratch.'/late.txt');
    }

    /**
     * The fork bomb is stopped by the process watch (a jail's processes, counted in its process tree) or by its time:
     * the limit on processes is shared by every jail (RLIMIT_NPROC counts the sandbox's single account).
     */
    public function testMemoryAndProcessesAreBoundedAndTheSandboxSurvives(): void
    {
        // Over the 512 MB of address space per process (Jail::$memoryBytes, sized for the Python packages).
        $memory = $this->bash('python3 -c "x = bytearray(600 * 1024 * 1024)"');
        self::assertNotSame(0, $memory['exit_code']);
        self::assertStringContainsString('MemoryError', $memory['stderr']);

        $bomb = $this->bash('bomb() { bomb | bomb & }; bomb; sleep 10', ['timeout' => 3]);
        self::assertTrue($bomb['processes_stopped'] || $bomb['timed_out'], (string) json_encode($bomb));

        self::assertSame("after\n", $this->bash('echo after')['stdout']);
    }

    /**
     * Every jail runs under the sandbox's single account, so RLIMIT_NPROC cannot bound one alone (debt X3): its
     * processes are counted in its process tree during the command, and over Jail::MAX_PROCESSES it is killed.
     */
    public function testAJailWithTooManyProcessesIsStopped(): void
    {
        $many = \sprintf('for i in $(seq %d); do sleep 20 & done; wait; echo survived', Jail::MAX_PROCESSES + 10);

        foreach ([['session' => true], ['conversation' => null]] as $options) {
            $result = $this->bash($many, $options);

            self::assertTrue($result['processes_stopped'], (string) json_encode($result));
            self::assertSame(-1, $result['exit_code']);
            self::assertStringNotContainsString('survived', $result['stdout']);
            self::assertFalse($result['timed_out'], 'Stopped by the watch, not by the timeout.');
        }

        $after = $this->bash('echo after', ['session' => true]);
        self::assertSame('started', $after['session'], 'The session was ended with its jail.');
        self::assertSame("after\n", $after['stdout']);
    }

    public function testTheOutputIsCapped(): void
    {
        $result = $this->bash('yes | head -c 300000');

        self::assertTrue($result['truncated']);
        self::assertLessThanOrEqual(100_000, \strlen($result['stdout']));
    }
}
