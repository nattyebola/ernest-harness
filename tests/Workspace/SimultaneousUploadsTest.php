<?php

declare(strict_types=1);

namespace App\Tests\Workspace;

use App\Entity\User;
use App\Tests\Isolation\TestFiles;
use App\User\UserManager;
use App\Workspace\FileScope;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Never replaces a file" holds between simultaneous requests too (two tabs sending a file of the same name): each
 * request claims its name before writing. Real processes, started together.
 */
final class SimultaneousUploadsTest extends KernelTestCase
{
    private const int PROCESSES = 8;

    public function testUploadsOfTheSameNameAtTheSameMomentAllKeepTheirFile(): void
    {
        $owner = new User();
        $owner->setEmail('marie@example.test');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($owner, 'un-mot-de-passe-solide');
        $users->save($owner);
        $root = self::getContainer()->get(Workspace::class)->directoryOf($owner);
        $filesystem = new Filesystem();
        $filesystem->mkdir($root);
        $files = self::getContainer()->get(WorkspaceFiles::class);
        $start = TestFiles::directory().'/start';

        $children = [];
        for ($i = 0; $i < self::PROCESSES; ++$i) {
            $upload = $filesystem->tempnam(TestFiles::directory(), 'upload');
            $filesystem->dumpFile($upload, 'content '.$i);
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if (0 === $pid) {
                // The child: waits for the others, sends its file, and leaves without running PHPUnit's shutdown.
                while (!is_file($start)) {
                    usleep(100);
                }
                $files->store(FileScope::account($owner), new UploadedFile($upload, 'notes.txt', null, null, true), '');
                posix_kill((int) getmypid(), \SIGKILL);
            }
            $children[] = $pid;
        }
        $filesystem->touch($start);
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $contents = [];
        foreach (Finder::create()->in($root)->files()->name('notes*.txt') as $file) {
            $contents[] = $file->getContents();
        }
        sort($contents);
        self::assertSame(array_map(static fn (int $i): string => 'content '.$i, range(0, self::PROCESSES - 1)), $contents);
    }
}
