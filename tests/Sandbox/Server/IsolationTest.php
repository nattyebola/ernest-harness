<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What a command sees and may change: its account read-only, its conversation's scratch/, nothing else.
 */
#[Group('sandbox')]
final class IsolationTest extends SandboxTestCase
{
    public function testTheCommandSeesItsAccountAndItsScratchOnly(): void
    {
        // conversations/ shows, empty: a tmpfs hides the other conversations' work directories.
        $result = $this->bash('pwd; ls -A; ls -A conversations | wc -l; find / -name "zz-*" 2>/dev/null | wc -l');

        self::assertSame("/work\nconversations\nprojet\nscratch\n0\n0\n", $result['stdout']);
        self::assertSame(0, $result['exit_code']);
    }

    public function testWritesGoToScratchOnly(): void
    {
        $result = $this->bash('echo nouveau > scratch/n.txt; echo écrasé > projet/a.txt; rm projet/b.txt; mkdir dossier');

        self::assertSame("nouveau\n", new Filesystem()->readFile($this->scratch.'/n.txt'));
        self::assertSame("alpha\nbêta\n", new Filesystem()->readFile($this->workspace.'/'.$this->root.'/projet/a.txt'));
        self::assertFileExists($this->workspace.'/'.$this->root.'/projet/b.txt');
        self::assertSame(3, substr_count($result['stderr'], 'Read-only file system'), $result['stderr']);
    }

    public function testWithoutConversationNothingIsWritable(): void
    {
        $result = $this->bash('ls -A; ls -A conversations | wc -l; touch x', ['conversation' => null]);

        self::assertSame("conversations\nprojet\n0\n", $result['stdout']);
        self::assertStringContainsString('Read-only file system', $result['stderr']);
    }

    /**
     * bwrap makes the jail's root and /dev as tmpfs without a size: writable, they escaped the quota on scratch/ and
     * could fill the container's memory. In a session as in a jail of one command.
     */
    public function testNothingIsWritableAroundTheAccount(): void
    {
        foreach ([['session' => true], ['conversation' => null]] as $options) {
            $result = $this->bash('for path in /z /library/z /dev/z /home/z /usr/z; do mkdir -p $path; done', $options);

            self::assertSame(5, substr_count($result['stderr'], 'Read-only file system'), $result['stderr']);
        }
    }

    /**
     * What programs need stays: /tmp and /dev/shm, both bounded, and the devices.
     */
    public function testTemporaryDirectoriesAreBoundedAndDevicesWork(): void
    {
        $result = $this->bash(<<<'BASH'
            df --output=size -k /tmp /dev/shm | tail -n 2 | tr -d ' '
            echo lost > /dev/null && head -c 4 /dev/urandom | wc -c
            python3 -c "import multiprocessing; print(multiprocessing.Lock().acquire())"
            head -c 20M /dev/zero > /dev/shm/z; rm /dev/shm/z
            BASH);

        self::assertSame("65536\n16384\n4\nTrue\n", $result['stdout'], $result['stderr']);
        self::assertStringContainsString('No space left on device', $result['stderr']);
    }

    public function testAMissingWorkDirectoryIsCreated(): void
    {
        $this->fs->remove($this->workspace.'/'.$this->root.'/conversations');

        $result = $this->bash('echo ok > scratch/a.txt && cat scratch/a.txt');

        self::assertSame("ok\n", $result['stdout']);
    }

    public function testNoSymlinkNoNestedJailNoNetwork(): void
    {
        $result = $this->bash(implode('; ', [
            'ln -s /etc scratch/lien && echo LINK',
            'unshare -r true && echo UNSHARE',
            'bwrap --ro-bind / / true 2>/dev/null && echo BWRAP',
            'python3 -c "import socket; socket.create_connection((\'sandbox\', 8080), 2)" 2>/dev/null && echo NETWORK',
            'php -r "exit(false === @fsockopen(\'127.0.0.1\', 8080) ? 1 : 0);" && echo LOOPBACK',
            'echo done',
        ]));

        self::assertSame("done\n", $result['stdout']);
        self::assertStringContainsString('Operation not permitted', $result['stderr']);
        self::assertFalse(is_link($this->scratch.'/lien'));
    }

    /**
     * The account is bound whole: a link in it stays a link, resolved inside the jail, where no other account is.
     */
    public function testALinkInTheAccountLeadsNowhereOutsideIt(): void
    {
        $this->fs->symlink('../'.basename($this->neighbour), $this->workspace.'/'.$this->root.'/voisin');
        $this->fs->symlink($this->workspace.'/'.$this->neighbour, $this->workspace.'/'.$this->root.'/projet/absolu');

        $result = $this->bash('cat voisin/zz-autre-compte.txt projet/absolu/zz-autre-compte.txt; ls -A /workspace');

        self::assertSame('', $result['stdout']);
        self::assertSame(3, substr_count($result['stderr'], 'No such file or directory'), $result['stderr']);
    }

    public function testALinkInPlaceOfConversationsIsRefused(): void
    {
        $root = $this->workspace.'/'.$this->root;
        $this->fs->remove($root.'/conversations');
        $this->fs->symlink('../'.basename($this->neighbour), $root.'/conversations');

        $response = $this->send('ls', ['conversation' => null]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('workdir_invalid', $response->toArray(false)['code'] ?? null, 'Told to the model in its language.');
    }

    public function testNeitherHostPathsNorTheConversationIdReachTheOutput(): void
    {
        $result = $this->bash('cat /proc/1/cmdline /proc/self/mountinfo; echo; env; ls /nonexistent');

        $output = $result['stdout'].$result['stderr'];
        self::assertStringNotContainsString($this->conversation, $output);
        self::assertStringNotContainsString('/workspace', $output);
    }

    /**
     * What Archiver checked by hand (zip slip, links) is now the jail's job: an entry may only land in scratch/.
     */
    public function testArchivesCannotWriteOutsideScratch(): void
    {
        $result = $this->bash(<<<'BASH'
            python3 -c "
            import zipfile, tarfile, io
            with zipfile.ZipFile('/tmp/piege.zip', 'w') as z:
                z.writestr('../../projet/pirate.txt', 'x')
                z.writestr('ok.txt', 'ok')
            with tarfile.open('/tmp/piege.tar', 'w') as t:
                link = tarfile.TarInfo('lien')
                link.type, link.linkname = tarfile.SYMTYPE, '/etc'
                t.addfile(link)
            "
            mkdir -p scratch/x && cd scratch/x && bsdtar -xf /tmp/piege.zip; bsdtar -xf /tmp/piege.tar; cd /work
            find scratch -mindepth 1 | sort
            BASH);

        self::assertSame("scratch/x\nscratch/x/ok.txt\n", $result['stdout'], $result['stderr']);
        self::assertFileDoesNotExist($this->workspace.'/'.$this->root.'/projet/pirate.txt');
        self::assertFileDoesNotExist($this->workspace.'/'.$this->root.'/pirate.txt');
    }
}
