<?php

declare(strict_types=1);

namespace App\Tests\Workspace;

use App\Entity\User;
use App\Tests\Isolation\TestFiles;
use App\User\UserManager;
use App\Workspace\FileRefused;
use App\Workspace\FileScope;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A name refused for another reason than being taken (here a read-only folder; a full disk or a quota alike) ends the
 * upload with an error, instead of trying "notes-2.txt", "notes-3.txt"… until PHP's time limit.
 */
final class UploadRefusedTest extends KernelTestCase
{
    public function testAnUploadIntoAFolderThatRefusesEveryNameFailsAtOnce(): void
    {
        $owner = new User();
        $owner->setEmail('marie@example.test');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($owner, 'un-mot-de-passe-solide');
        $users->save($owner);
        $filesystem = new Filesystem();
        $locked = self::getContainer()->get(Workspace::class)->directoryOf($owner).'/locked';
        $filesystem->mkdir($locked);
        $filesystem->chmod($locked, 0o555);
        $upload = $filesystem->tempnam(TestFiles::directory(), 'upload');
        $filesystem->dumpFile($upload, 'content');

        try {
            self::getContainer()->get(WorkspaceFiles::class)->store(FileScope::account($owner), new UploadedFile($upload, 'notes.txt', null, null, true), 'locked');
            self::fail('A folder that refuses every name must refuse the upload.');
        } catch (FileRefused $e) {
            self::assertSame('files.action_failed', $e->getMessage());
        } finally {
            $filesystem->chmod($locked, 0o755);
        }
    }
}
