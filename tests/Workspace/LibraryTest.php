<?php

declare(strict_types=1);

namespace App\Tests\Workspace;

use App\Entity\User;
use App\Tests\Isolation\TestFiles;
use App\Workspace\Library;
use App\Workspace\LibraryShelf;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Which reference documents a turn gets, and how they are listed to the model.
 */
final class LibraryTest extends TestCase
{
    private string $base;
    private string $shipped;
    private Filesystem $fs;
    private WorkspaceScope $scope;
    private Library $library;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->base = TestFiles::directory().'/library-workspace';
        $this->shipped = TestFiles::directory().'/library-shipped';
        $this->fs->mkdir($this->base);
        $this->scope = new WorkspaceScope();
        $this->library = new Library(new Workspace($this->base, $this->scope), $this->scope, $this->shipped);
    }

    public function testAnAccountGetsTheShippedAndTheAdminsDocuments(): void
    {
        $this->scope->enter(new User(), Uuid::v7());
        self::assertSame([], $this->library->outline(), 'Nothing to tell the model about.');
        self::assertSame('_library', $this->library->relativeRoot(), 'Created: adding the first document changes no mount.');

        $this->fs->dumpFile($this->shipped.'/rendus/cartes.md', 'c');
        $this->fs->dumpFile($this->shipped.'/.gitkeep', '');
        $this->fs->dumpFile($this->base.'/_library/programmes/cycle-3.md', 'p');
        $this->fs->symlink('/etc/hostname', $this->base.'/_library/lien.txt');

        self::assertSame(['/library/ernest/rendus/cartes.md', '/library/admin/programmes/cycle-3.md'], $this->library->outline(), 'Neither hidden files nor links.');
    }

    public function testATrialGetsItsOwnLibraryNeverTheAdmins(): void
    {
        $this->fs->dumpFile($this->base.'/_library/secret-de-cette-installation.md', 'x');
        $trial = Uuid::v7();
        $this->scope->enter(null, $trial);

        self::assertNull($this->library->relativeRoot());
        self::assertSame([], $this->library->outline());

        $this->fs->dumpFile($this->base.'/_shared/conversations/'.$trial->toRfc4122().'-library/faits.md', 'f');
        self::assertSame('_shared/conversations/'.$trial->toRfc4122().'-library', $this->library->relativeRoot());
        self::assertSame(['/library/admin/faits.md'], $this->library->outline());
    }

    public function testOutsideATurnTheAdminsDocumentsCount(): void
    {
        $this->fs->dumpFile($this->base.'/_library/a.md', 'a');

        self::assertSame(['/library/admin/a.md'], $this->library->outline(), 'What the composer\'s "Context" measures.');
        self::assertNull($this->library->directoryOf(LibraryShelf::Ernest), 'No shipped folder: no shelf.');
    }

    public function testALargeLibraryIsListedByFolder(): void
    {
        for ($i = 0; $i < Library::MAX_LINES; ++$i) {
            $this->fs->dumpFile($this->base.'/_library/programmes/cycle/'.$i.'.md', 'x');
        }
        $this->fs->dumpFile($this->base.'/_library/lisez-moi.md', 'x');

        self::assertSame(['/library/admin/ (1)', '/library/admin/programmes/ (60)'], $this->library->outline());

        for ($i = 0; $i < Library::MAX_LINES; ++$i) {
            $this->fs->dumpFile($this->base.'/_library/dossier-'.$i.'/a.md', 'x');
        }
        $outline = $this->library->outline();
        self::assertCount(Library::MAX_LINES + 1, $outline);
        self::assertSame('…', $outline[Library::MAX_LINES]);
    }
}
