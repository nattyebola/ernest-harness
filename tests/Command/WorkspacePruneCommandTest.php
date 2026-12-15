<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Workspace\Workspace;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

/**
 * Pruning the shared work directories of console conversations.
 */
final class WorkspacePruneCommandTest extends KernelTestCase
{
    private CommandTester $tester;
    private string $conversations;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->tester = new CommandTester(new Application(self::bootKernel())->find('app:workspace:prune'));
        $this->filesystem = new Filesystem();
        $this->conversations = self::getContainer()->get(Workspace::class)->directoryOf(null).'/'.Workspace::CONVERSATIONS;
    }

    /**
     * @param array<string, int> $files relative path => age in days
     */
    private function directory(string $name, int $ageInDays, array $files = []): string
    {
        $directory = $this->conversations.'/'.$name;
        $this->filesystem->mkdir($directory);
        foreach ($files as $file => $fileAge) {
            $this->filesystem->dumpFile($directory.'/'.$file, 'brouillon');
            $this->filesystem->touch($directory.'/'.$file, time() - $fileAge * 86400);
        }
        $this->filesystem->touch($directory, time() - $ageInDays * 86400);

        return $directory;
    }

    public function testAnOldDirectoryGoesAndARecentOneStays(): void
    {
        $old = $this->directory(Uuid::v7()->toRfc4122(), 40, ['notes.md' => 40]);
        $recent = $this->directory(Uuid::v7()->toRfc4122(), 2, ['notes.md' => 2]);

        $this->tester->execute([]);

        $this->tester->assertCommandIsSuccessful();
        self::assertDirectoryDoesNotExist($old);
        self::assertDirectoryExists($recent);
        self::assertStringContainsString('Directories deleted: 1', $this->tester->getDisplay());
    }

    public function testATrialsLibraryLeftByACrashGoesToo(): void
    {
        $library = $this->directory(Uuid::v7()->toRfc4122().Workspace::TRIAL_LIBRARY_SUFFIX, 40, ['programme.md' => 40]);

        $this->tester->execute([]);

        self::assertDirectoryDoesNotExist($library);
    }

    public function testARecentFileDeepInsideKeepsTheDirectory(): void
    {
        // The directory itself looks old: only its content was touched lately.
        $directory = $this->directory(Uuid::v7()->toRfc4122(), 40, ['vieux.md' => 40, 'sous/dossier/recent.txt' => 1]);
        $this->filesystem->touch($directory, time() - 40 * 86400);

        $this->tester->execute([]);

        self::assertDirectoryExists($directory);
    }

    public function testDryRunAndThresholdAndForeignDirectories(): void
    {
        $old = $this->directory($id = Uuid::v7()->toRfc4122(), 10);
        $foreign = $this->directory('pas-une-conversation', 400);

        $this->tester->execute(['--days' => '7', '--dry-run' => true]);
        self::assertDirectoryExists($old, 'Dry run: nothing deleted.');
        self::assertStringContainsString($id, $this->tester->getDisplay());
        self::assertStringContainsString('Directories that would be deleted: 1', $this->tester->getDisplay());

        $this->tester->execute(['--days' => '7']);
        self::assertDirectoryDoesNotExist($old);
        self::assertDirectoryExists($foreign, 'Only directories named after a conversation are pruned.');
    }

    public function testALinkIsRemovedWithoutTouchingItsTarget(): void
    {
        $target = $this->directory('cible-hors-conversation', 400, ['garde.txt' => 400]);
        $directory = $this->directory(Uuid::v7()->toRfc4122(), 40);
        $this->filesystem->symlink($target, $directory.'/lien');
        // The link's own date (lstat) must be old too; PHP's touch() (and Filesystem::touch()) follows links and has
        // no lutimes(): the touch command does it.
        new Process(['touch', '-h', '-d', '-40 days', $directory.'/lien'])->mustRun();
        $this->filesystem->touch($directory, time() - 40 * 86400);

        $this->tester->execute([]);

        self::assertDirectoryDoesNotExist($directory);
        self::assertFileExists($target.'/garde.txt', 'The target of a link is never followed.');
    }

    public function testZeroDaysIsRefused(): void
    {
        self::assertSame(Command::INVALID, $this->tester->execute(['--days' => '0']));
    }
}
