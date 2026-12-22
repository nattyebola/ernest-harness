<?php

declare(strict_types=1);

namespace App\Tests\Sandbox;

use App\Sandbox\Jail;
use App\Sandbox\JailBusy;
use App\Tests\Isolation\TestFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * How the jail is assembled: which entries of the account are bound, in which order, with which environment.
 * Pure PHP; JailServerTest runs the same jail for real.
 */
final class JailTest extends TestCase
{
    private const string CONVERSATION = '0190eeee-0000-7000-8000-000000000005';

    private string $root;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = TestFiles::directory().'/jail/users/42';
        $this->fs->dumpFile($this->root.'/notes.txt', 'x');
        $this->fs->dumpFile($this->root.'/.cache/y', 'y');
        $this->fs->dumpFile($this->root.'/projet/a.txt', 'a');
        $this->fs->dumpFile($this->root.'/scratch/old.txt', 'masked by the alias');
        $this->fs->mkdir($this->root.'/conversations/'.self::CONVERSATION);
        $this->fs->symlink('/etc', $this->root.'/lien');
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<array{string, string}> source => destination, in order
     */
    private function binds(array $arguments, string $option): array
    {
        $binds = [];
        foreach ($arguments as $i => $argument) {
            if ($option === $argument) {
                $binds[] = [$arguments[$i + 1], $arguments[$i + 2]];
            }
        }

        return $binds;
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<array{string, string}>
     */
    private function libraryBinds(array $arguments): array
    {
        return array_values(array_filter($this->binds($arguments, '--ro-bind'), static fn (array $bind): bool => str_starts_with($bind[1], '/library')));
    }

    /**
     * The account in one bind, so that its files may change without restarting the session; the
     * other conversations' work directories under an empty tmpfs mounted before scratch/.
     */
    public function testTheAccountIsBoundWholeWithConversationsHiddenBeforeScratch(): void
    {
        $scratch = $this->root.'/conversations/'.self::CONVERSATION;
        $arguments = new Jail()->arguments($this->root, $scratch, 'Europe/Paris');

        self::assertSame([[$this->root, '/work'], [$scratch, '/work/scratch']], $this->binds($arguments, '--bind'));
        self::assertSame([], array_values(array_filter($this->binds($arguments, '--ro-bind'), static fn (array $bind): bool => str_starts_with($bind[1], '/work'))));
        $tmpfs = array_search('/work/conversations', $arguments, true);
        self::assertIsInt($tmpfs);
        self::assertSame('--tmpfs', $arguments[$tmpfs - 1]);
        self::assertLessThan(array_search($scratch, $arguments, true), $tmpfs);
    }

    public function testTheAccountAndTheHiddenConversationsAreReadOnlyOnceEverythingIsBound(): void
    {
        $arguments = new Jail()->arguments($this->root, $this->root.'/conversations/'.self::CONVERSATION, 'UTC');

        $remounts = [];
        foreach ($arguments as $i => $argument) {
            if ('--remount-ro' === $argument) {
                $remounts[$i] = $arguments[$i + 1];
            }
        }
        self::assertSame(['/dev', '/work/conversations', '/work', '/'], array_values($remounts));
        $binds = array_keys($arguments, '--bind', true);
        self::assertGreaterThan((int) end($binds), array_key_last($remounts));
        self::assertContains('--clearenv', $arguments);
        self::assertContains('--unshare-all', $arguments);
        self::assertContains('--die-with-parent', $arguments);
    }

    public function testWithoutConversationNothingIsWritableAndAScratchFolderStaysVisible(): void
    {
        $arguments = new Jail()->arguments($this->root, null, 'UTC');

        // The account's real "scratch" comes with the account: nothing is bound over it.
        self::assertSame([[$this->root, '/work']], $this->binds($arguments, '--bind'));
        $remounts = array_map(static fn (int $i): string => $arguments[$i + 1], array_keys($arguments, '--remount-ro', true));
        self::assertContains('/work', $remounts);
        self::assertSame('/', end($remounts));
    }

    public function testWithoutAConversationsFolderNothingIsMountedOverIt(): void
    {
        $this->fs->remove($this->root.'/conversations');

        self::assertNotContains('/work/conversations', new Jail()->arguments($this->root, null, 'UTC'));
    }

    /**
     * The reference documents, read-only and outside the account; a folder that does not exist (or is a link) is left
     * out, the jail still starts.
     */
    public function testTheLibraryIsBoundReadOnlyOutsideTheAccount(): void
    {
        $workspace = \dirname($this->root, 2);
        $this->fs->mkdir([$workspace.'/_library', $workspace.'/shipped']);
        $jail = new Jail($workspace, shippedLibrary: $workspace.'/shipped');

        self::assertSame(
            [[$workspace.'/shipped', '/library/ernest'], [$workspace.'/_library', '/library/admin']],
            $this->libraryBinds($jail->arguments($this->root, null, 'UTC', '_library')),
        );
        self::assertSame([[$workspace.'/shipped', '/library/ernest']], $this->libraryBinds($jail->arguments($this->root, null, 'UTC')), 'None named.');

        $this->fs->symlink('/etc', $workspace.'/lien');
        $arguments = new Jail($workspace, shippedLibrary: $workspace.'/absent')->arguments($this->root, null, 'UTC', 'lien');
        self::assertSame([], $this->libraryBinds($arguments));
    }

    public function testTheEnvironmentIsAnOrdinaryAccount(): void
    {
        $arguments = new Jail()->arguments($this->root, null, 'Europe/Paris');

        $environment = [];
        foreach ($this->binds($arguments, '--setenv') as [$name, $value]) {
            $environment[$name] = $value;
        }
        self::assertSame('/work', $environment['HOME']);
        self::assertSame('user', $environment['USER']);
        self::assertSame('Europe/Paris', $environment['TZ']);
        self::assertSame('C.UTF-8', $environment['LANG']);
        self::assertArrayNotHasKey('SANDBOX_URL', $environment);
    }

    /**
     * A lock wait never eats the time of the command it is for. Past the request's deadline minus the
     * command, a start and a stop, the request is refused at once (503, nothing ran) instead of answering after the
     * worker's HTTP client gave up.
     */
    public function testALockWaitLeavesTheCommandItsTimeWithinTheRequestsDeadline(): void
    {
        $sessions = TestFiles::directory().'/jail-sessions';
        $this->fs->mkdir($sessions);
        // Another command of the conversation holds its lock (a second open file description waits like another process).
        $held = fopen($sessions.'/'.self::CONVERSATION.'.lock', 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, \LOCK_EX));
        // A request of 12 s: 1 s for the command, 5 for a start, 5 for a stop, so 1 s of wait at most (not lockWait's 40).
        $jail = new Jail(\dirname($this->root, 2), sessions: $sessions, lockWait: 40.0, requestSeconds: 12.0);

        $start = hrtime(true);
        try {
            $jail->runInSession('users/42', self::CONVERSATION, 'true', timeout: 1.0);
            self::fail('The lock is held: the command cannot run.');
        } catch (JailBusy) {
        } finally {
            flock($held, \LOCK_UN);
            fclose($held);
        }

        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * Stop during a command: the session's pid is read once. A missing or empty pid file (a session
     * starting) kills nothing; never kill(0), which would take the sandbox server's whole process group (here PHPUnit).
     */
    public function testAnInterruptKillsTheSessionsShellOnlyWhenItsPidIsKnown(): void
    {
        $sessions = TestFiles::directory().'/jail-sessions';
        $pidFile = $sessions.'/'.self::CONVERSATION.'/pid';
        $this->fs->mkdir(\dirname($pidFile));
        $jail = new Jail(sessions: $sessions);

        self::assertFalse($jail->stopSessionOf(self::CONVERSATION, true), 'No pid file yet.');
        $this->fs->dumpFile($pidFile, '');
        self::assertFalse($jail->stopSessionOf(self::CONVERSATION, true), 'Empty pid file: the session is starting.');

        $shell = new Process(['sleep', '30']);
        $shell->start();
        $this->fs->dumpFile($pidFile, (string) $shell->getPid());
        self::assertTrue($jail->stopSessionOf(self::CONVERSATION, true));
        try {
            $shell->wait();
            self::fail('The shell must have been killed.');
        } catch (ProcessSignaledException $e) {
            self::assertSame(9, $e->getSignal());
        }
    }
}
