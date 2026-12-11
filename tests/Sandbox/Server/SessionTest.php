<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use App\Sandbox\Jail;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Terminal protocol: one shell per conversation, kept between commands like a terminal window.
 */
#[Group('sandbox')]
final class SessionTest extends SandboxTestCase
{
    /**
     * Keeps the shell busy until it has used 3 s of CPU (fields 14 and 15 of /proc/$$/stat, in ticks of 1/100 s), at most
     * 20 s by the clock. Three seconds by the clock were not enough under parallel tests: the shell sometimes got less
     * than 2 s of CPU. IFS is set for `read` alone: the model may have changed it for the session.
     */
    private const string BURN_THREE_CPU_SECONDS = 'end=$((SECONDS + 20)); while (( SECONDS < end )); do IFS=\' \' read -r -a s < /proc/$$/stat; (( s[13] + s[14] >= 300 )) && break; done';

    public function testASessionKeepsItsDirectoryVariablesAndFunctions(): void
    {
        $session = ['session' => true];

        $first = $this->bash('cd projet && TOTAL=42 && greet() { echo "bonjour $1"; }', $session);
        $second = $this->bash('pwd; echo $TOTAL; greet monde; cat a.txt | head -1', $session);

        self::assertSame('started', $first['session']);
        self::assertSame('continued', $second['session']);
        self::assertSame("/work/projet\n42\nbonjour monde\nalpha\n", $second['stdout'], $second['stderr']);
        self::assertSame('/work', trim($this->bash('pwd')['stdout']), 'Without a session, every command starts afresh.');
    }

    /**
     * A jail does not inherit the sandbox's lock descriptors: the model could hold the lock of every jail start.
     */
    public function testTheJailInheritsNoDescriptorOfTheSandbox(): void
    {
        $session = $this->bash('ls -l /proc/$$/fd', ['session' => true]);
        $single = $this->bash('ls -l /proc/$$/fd');

        foreach ([$session, $single] as $result) {
            self::assertStringNotContainsString('.lock', $result['stdout'], $result['stdout']);
        }
    }

    public function testEachConversationHasItsOwnSession(): void
    {
        $this->bash('cd projet', ['session' => true]);

        $other = $this->bash('pwd; ls -A scratch', ['session' => true, 'conversation' => $this->other]);

        self::assertSame("/work\nzz-autre-conversation.txt\n", $other['stdout'], $other['stderr']);
    }

    public function testMultiLineScriptsAndCommandsReadingStdinWork(): void
    {
        $session = ['session' => true];

        $script = $this->bash("python3 - <<'EOF'\ntotal = 0\nfor line in open('projet/a.txt'):\n    total += len(line)\nprint(total)\nEOF", $session);
        // read has nothing to read: it must not swallow the shell's next command.
        $read = $this->bash('read line; echo "lu: [$line]"', $session);
        $next = $this->bash('echo suivante', $session);

        self::assertSame("11\n", $script['stdout'], $script['stderr']);
        self::assertSame("lu: []\n", $read['stdout']);
        self::assertSame("suivante\n", $next['stdout']);
    }

    /**
     * `exit` ends the session with the shell's own exit code (bwrap's JSON status), where -1 was all the model saw.
     */
    public function testATimeoutOrAnExitStartsAFreshSession(): void
    {
        $session = ['session' => true];
        $this->bash('cd projet && X=1', $session);

        $slow = $this->bash('sleep 20', [...$session, 'timeout' => 1]);
        $after = $this->bash('pwd; echo "x=$X"', $session);
        $exit = $this->bash('exit 3', $session);
        $afterExit = $this->bash('echo ok', $session);

        self::assertTrue($slow['timed_out']);
        self::assertTrue($slow['session_ended']);
        self::assertSame('started', $after['session']);
        self::assertSame("/work\nx=\n", $after['stdout']);
        self::assertFalse($after['session_ended']);
        self::assertSame(3, $exit['exit_code']);
        self::assertTrue($exit['session_ended']);
        self::assertSame('started', $afterExit['session']);
        self::assertSame("ok\n", $afterExit['stdout']);
    }

    /**
     * The shell's CPU does not count against one 30 s limit over the session's whole life, which would kill it at the
     * third command burning 12 s: its soft limit is raised before each command, and what the command starts (a
     * background job too) inherits it.
     */
    public function testTheShellsCpuLimitIsRaisedBeforeEachCommand(): void
    {
        $session = ['session' => true];
        $this->bash('X=kept; '.self::BURN_THREE_CPU_SECONDS, $session);

        $after = $this->bash('read -r -a s < /proc/$$/stat; echo $(( s[13] + s[14] )); ulimit -S -t; ulimit -H -t; sh -c "ulimit -S -t"; echo $X', $session);

        self::assertSame('continued', $after['session']);
        [$ticks, $soft, $hard, $child, $variable] = explode("\n", trim($after['stdout']));
        self::assertGreaterThanOrEqual(32, (int) $soft, 'Raised past 30 s after the shell used CPU.');
        self::assertLessThanOrEqual(intdiv((int) $ticks + 99, 100) + 30, (int) $soft);
        self::assertSame((string) Jail::SESSION_CPU_SECONDS, $hard);
        self::assertSame($soft, $child, 'A process started by the command inherits the soft limit.');
        self::assertSame('kept', $variable);
    }

    /** The limit is read the same way after the model changed IFS and turned on set -u for the rest of the session. */
    public function testTheShellsCpuLimitDoesNotDependOnTheModelsSettings(): void
    {
        $session = ['session' => true];
        $this->bash('IFS=$\'\n\'; set -u; '.self::BURN_THREE_CPU_SECONDS, $session);

        $after = $this->bash('ulimit -S -t', $session);

        self::assertSame('continued', $after['session']);
        self::assertGreaterThanOrEqual(32, (int) trim($after['stdout']), 'Not 30 s from an empty field.');
    }

    /**
     * The account is bound whole: a file added since the jail started shows at once, and the
     * shell keeps its directory.
     */
    public function testANewFileAtTheTopOfTheAccountShowsWithoutRestartingTheSession(): void
    {
        $this->bash('cd projet', ['session' => true]);
        $this->fs->dumpFile($this->workspace.'/'.$this->root.'/nouveau.txt', 'neuf');

        $result = $this->bash('pwd; cat ../nouveau.txt', ['session' => true]);

        self::assertSame('continued', $result['session']);
        self::assertSame("/work/projet\nneuf", $result['stdout'], $result['stderr']);
    }

    /**
     * A top-level file deleted then created again under the same name (an upload that replaces it, the file manager)
     * is read anew, session kept (bound entry by entry, it would keep its old inode and restart the session).
     */
    public function testATopLevelFileReplacedUnderTheSameNameKeepsTheSession(): void
    {
        $notes = $this->workspace.'/'.$this->root.'/notes.txt';
        $this->fs->dumpFile($notes, 'ancien');
        self::assertSame('ancien', $this->bash('X=gardé; cat notes.txt', ['session' => true])['stdout']);
        $this->fs->remove($notes);
        $this->fs->dumpFile($notes, 'nouveau');

        $result = $this->bash('cat notes.txt; echo " $X"', ['session' => true]);

        self::assertSame("nouveau gardé\n", $result['stdout'], $result['stderr']);
        self::assertSame('continued', $result['session']);
    }

    public function testATopLevelDirectoryReplacedUnderTheSameNameKeepsTheSession(): void
    {
        $project = $this->workspace.'/'.$this->root.'/projet';
        $this->bash('ls projet', ['session' => true]);
        $this->fs->remove($project);
        $this->fs->dumpFile($project.'/c.txt', 'remplacé');

        $result = $this->bash('ls projet', ['session' => true]);

        self::assertSame("c.txt\n", $result['stdout'], $result['stderr']);
        self::assertSame('continued', $result['session']);
    }

    /**
     * The tmpfs over conversations/ is mounted when the jail starts: a conversation created since stays hidden.
     */
    public function testAConversationCreatedSinceTheJailStartedStaysHidden(): void
    {
        $this->bash('true', ['session' => true]);
        $this->fs->dumpFile($this->workspace.'/'.$this->root.'/conversations/'.Uuid::v4()->toRfc4122().'/zz-nouvelle.txt', 'x');

        $result = $this->bash('ls -A conversations | wc -l; touch conversations/x', ['session' => true]);

        self::assertSame('continued', $result['session']);
        self::assertSame("0\n", $result['stdout']);
        self::assertStringContainsString('Read-only file system', $result['stderr']);
    }

    /**
     * Written in place, a file keeps its inode and the mount shows the change: no reason to lose the shell's state.
     */
    public function testATopLevelFileChangedInPlaceKeepsTheSession(): void
    {
        $notes = $this->workspace.'/'.$this->root.'/notes.txt';
        $this->fs->dumpFile($notes, 'un');
        $this->bash('X=gardé; cat notes.txt', ['session' => true]);
        $this->fs->appendToFile($notes, ' deux');

        $result = $this->bash('cat notes.txt; echo " $X"', ['session' => true]);

        self::assertSame('continued', $result['session']);
        self::assertSame("un deux gardé\n", $result['stdout'], $result['stderr']);
    }

    /**
     * The end of an eval trial, a deleted conversation: its shell stops now instead of after 10 minutes idle.
     */
    public function testASessionIsStoppedOnRequest(): void
    {
        $session = ['session' => true];
        $this->bash('cd projet', $session);

        self::assertSame(['stopped' => true], $this->stop($this->conversation)->toArray());
        $after = $this->bash('pwd', $session);
        self::assertSame('started', $after['session'], 'A new shell: the state is gone.');
        self::assertSame('/work', trim($after['stdout']));

        self::assertSame(['stopped' => false], $this->stop($this->other)->toArray(), 'No shell: nothing to stop.');
        $stop = fn (mixed $conversation): ResponseInterface => $this->client->request('POST', '/session/stop', ['json' => ['conversation' => $conversation]]);
        self::assertSame(400, $stop('../../etc')->getStatusCode());
        self::assertSame(400, $stop(null)->getStatusCode());
    }

    /**
     * The user stops the turn during a command: the shell is killed without waiting for the command, whose
     * own request answers at once.
     */
    public function testARunningCommandIsInterruptedWithoutWaitingForIt(): void
    {
        $session = ['session' => true];
        $this->bash('cd projet', $session);
        $running = $this->send('sleep 20', $session);
        // Sent, and running for a second.
        foreach ($this->client->stream($running, 1.0) as $chunk) {
            if ($chunk->isTimeout()) {
                break;
            }
        }

        $start = hrtime(true);
        $interrupt = $this->client->request('POST', '/session/stop', ['json' => ['conversation' => $this->conversation, 'interrupt' => true]]);
        self::assertSame(['stopped' => true], $interrupt->toArray());
        $result = $this->decode($running);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertLessThan(2.0, $seconds, 'The command did not run its 20 s.');
        self::assertTrue($result['session_ended']);
        self::assertSame('started', $this->bash('pwd', $session)['session'], 'A new shell afterwards.');
        self::assertSame(['stopped' => false], $this->client->request('POST', '/session/stop', ['json' => ['conversation' => $this->other, 'interrupt' => true]])->toArray(), 'No shell: nothing to interrupt.');
        self::assertSame(400, $this->client->request('POST', '/session/stop', ['json' => ['conversation' => $this->conversation, 'interrupt' => 'yes']])->getStatusCode());
    }
}
