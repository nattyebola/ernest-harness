<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The quota on scratch/: watched during each command, writes blocked once over it, deletions still possible.
 */
#[Group('sandbox')]
final class QuotaTest extends SandboxTestCase
{
    /**
     * An archive bomb built in the jail's /tmp (40 × 30 MB of zeros, about 1 MB compressed), then extracted into
     * scratch/: the quota is watched during the command, so the jail is killed long before 1.2 GB reach the disk
     * (overshoot measured under gVisor: 88 to 270 MB, half a second to a second of writing).
     */
    public function testAnArchiveBombIsStoppedDuringTheCommand(): void
    {
        $quota = ['quota_bytes' => 10 * 1024 * 1024];
        $bomb = <<<'BASH'
            python3 -c "
            import zipfile
            with zipfile.ZipFile('/tmp/bombe.zip', 'w', zipfile.ZIP_DEFLATED) as z:
                for i in range(40):
                    z.writestr(f'zero{i}.bin', bytes(30 * 1024 * 1024))
            " && ls -s /tmp/bombe.zip >&2 && bsdtar -xf /tmp/bombe.zip -C scratch && echo extracted
            BASH;

        $result = $this->bash($bomb, $quota);

        self::assertTrue($result['quota_stopped'], $result['stderr']);
        self::assertSame(-1, $result['exit_code']);
        self::assertStringNotContainsString('extracted', $result['stdout']);
        self::assertTrue($result['quota_exceeded']);
        self::assertLessThan(600 * 1024 * 1024, array_sum(array_map(static fn (SplFileInfo $file): int => (int) $file->getSize(), iterator_to_array(new Finder()->files()->in($this->scratch)->depth(0)))));

        self::assertTrue($this->bash('true', $quota)['writes_blocked']);
    }

    public function testOverQuotaOnlyDeletionsWork(): void
    {
        $quota = ['quota_bytes' => 64 * 1024];

        $filled = $this->bash('head -c 100000 /dev/zero > scratch/gros.bin', $quota);
        self::assertSame(0, $filled['exit_code']);
        self::assertFalse($filled['writes_blocked']);
        self::assertTrue($filled['quota_exceeded']);

        $blocked = $this->bash('echo x > scratch/petit.txt; echo continued', $quota);
        self::assertTrue($blocked['writes_blocked']);
        self::assertSame("continued\n", $blocked['stdout']);
        self::assertStringContainsString('File too large', $blocked['stderr']);
        self::assertSame(0, filesize($this->scratch.'/petit.txt') ?: 0);

        $freed = $this->bash('rm scratch/gros.bin scratch/petit.txt && echo freed', $quota);
        self::assertSame("freed\n", $freed['stdout']);
        self::assertFalse($freed['quota_exceeded']);

        self::assertFalse($this->bash('echo x > scratch/petit.txt', $quota)['writes_blocked']);
    }

    /**
     * A background job keeps writing once its command has answered: the session's SessionWatch kills it, and the next
     * command says so (a fresh shell, the model told).
     */
    public function testASessionsBackgroundJobIsStoppedBetweenCommands(): void
    {
        $session = ['session' => true, 'quota_bytes' => 1024 * 1024];
        // One process, not a shell loop starting one per file: every jail shares the same process limit (debt X3), and
        // LimitsTest's fork bomb, running next to this test, would stall the loop long before its growth is seen.
        $job = <<<'BASH'
            python3 -c '
            import time
            for i in range(400):
                with open(f"scratch/f{i}", "wb") as file:
                    file.write(bytes(1_000_000))
                time.sleep(0.02)
            ' >/dev/null 2>&1 & echo started
            BASH;
        $started = $this->bash($job, $session);
        self::assertSame("started\n", $started['stdout']);

        // The watch reads scratch/ every 2 s: over the quota once, then grown by more than SessionWatch::GROWTH_BYTES.
        // Stopped = no new file for 5 s, longer than between two readings: on a busy machine (CI), the job alone may
        // pause for a second without having been stopped.
        $files = 0;
        $since = $start = microtime(true);
        do {
            usleep(250_000);
            $count = new Finder()->files()->in($this->scratch)->name('f*')->count();
            if ($count > $files) {
                $files = $count;
                $since = microtime(true);
            }
        } while (microtime(true) - $since < 5 && microtime(true) - $start < 60);

        self::assertLessThan(400, $files, 'The background job was never stopped.');
        self::assertSame('restarted', $this->bash('true', $session)['session']);
    }

    public function testAnUnreadableFolderInScratchCountsAsOverQuota(): void
    {
        $this->bash('mkdir scratch/cache && chmod 000 scratch/cache');

        $result = $this->bash('chmod 755 scratch/cache && echo reopened');

        self::assertTrue($result['writes_blocked']);
        self::assertSame("reopened\n", $result['stdout']);
        self::assertFalse($result['quota_exceeded']);
    }

    public function testOverQuotaASessionCanStillDelete(): void
    {
        $session = ['session' => true, 'quota_bytes' => 64 * 1024];
        $this->bash('head -c 100000 /dev/zero > scratch/gros.bin', $session);

        $blocked = $this->bash('cd scratch; echo x > petit.txt; echo continued', $session);
        $freed = $this->bash('rm scratch/gros.bin scratch/petit.txt && echo freed', $session);

        self::assertTrue($blocked['writes_blocked']);
        self::assertStringContainsString('File too large', $blocked['stderr']);
        self::assertSame("continued\n", $blocked['stdout']);
        self::assertSame("freed\n", $freed['stdout'], 'The blocked command ran in a subshell: its cd did not stick.');
        self::assertFalse($freed['quota_exceeded']);
    }
}
