<?php

declare(strict_types=1);

namespace App\Tests\Workspace;

use App\Tests\Isolation\TestFiles;
use App\Workspace\PathGuard;
use App\Workspace\PathRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What the file manager may open (resolveDirectory) and change (resolveEntry): the security boundary between a
 * user's click and the disk.
 */
final class PathGuardTest extends TestCase
{
    private const string CONVERSATION = '01936f8e-0000-7000-8000-000000000001';

    private string $root;

    protected function setUp(): void
    {
        $filesystem = new Filesystem();
        $this->root = TestFiles::directory().'/guard';
        $filesystem->mkdir([
            $this->root.'/photos/plage',
            $this->root.'/.cache',
            $this->root.'/photos/.vignettes',
            $this->root.'/conversations/'.self::CONVERSATION.'/sortie',
            $this->root.'/conversations/01936f8e-0000-7000-8000-000000000002',
        ]);
        $filesystem->dumpFile($this->root.'/notes.txt', 'n');
        $filesystem->symlink($this->root.'/photos', $this->root.'/conversations/'.self::CONVERSATION.'/lien');
        $this->root = (string) realpath($this->root);
    }

    public function testADirectoryToOpenIsAPlaceOrAVisibleFolderInside(): void
    {
        $guard = $this->guard();

        self::assertSame($this->root, $guard->resolveDirectory(''));
        self::assertSame($this->root.'/conversations/'.self::CONVERSATION, $guard->resolveDirectory('scratch'));
        self::assertSame($this->root.'/conversations/'.self::CONVERSATION.'/sortie', $guard->resolveDirectory('scratch/sortie'));
        self::assertSame($this->root.'/photos/plage', $guard->resolveDirectory('/photos/plage/'));
    }

    #[DataProvider('directoriesRefused')]
    public function testADirectoryToOpenIsRefused(string $path): void
    {
        $this->expectException(PathRefused::class);

        $this->guard()->resolveDirectory($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function directoriesRefused(): iterable
    {
        yield 'conversations/' => ['conversations'];
        yield 'another conversation' => ['conversations/01936f8e-0000-7000-8000-000000000002'];
        yield 'hidden' => ['.cache'];
        yield 'inside a hidden one' => ['photos/.vignettes'];
        yield 'through a link' => ['scratch/lien'];
        yield 'through a link, further' => ['scratch/lien/plage'];
        yield 'a file' => ['notes.txt'];
        yield 'out of the workspace' => ['../'];
        yield 'absent' => ['absent'];
    }

    public function testAnEntryToChangeIsAFileOrAFolderNeverAPlace(): void
    {
        $guard = $this->guard();

        self::assertSame($this->root.'/notes.txt', $guard->resolveEntry('notes.txt'));
        self::assertSame($this->root.'/photos', $guard->resolveEntry('photos'));
        self::assertSame($this->root.'/conversations/'.self::CONVERSATION.'/sortie', $guard->resolveEntry('scratch/sortie'));
    }

    public function testANameIsNeverTrimmed(): void
    {
        // A quoting slip of the model: two files the list shows alike, each one its own.
        new Filesystem()->dumpFile($this->root.'/notes.txt ', 'other');
        $guard = $this->guard();

        self::assertSame($this->root.'/notes.txt ', $guard->resolveEntry('notes.txt '));
        self::assertSame($this->root.'/notes.txt ', $guard->resolve('notes.txt '));
        self::assertSame($this->root.'/notes.txt', $guard->resolveEntry('notes.txt'));
    }

    #[DataProvider('entriesRefused')]
    public function testAnEntryToChangeIsRefused(string $path): void
    {
        $this->expectException(PathRefused::class);

        $this->guard()->resolveEntry($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entriesRefused(): iterable
    {
        yield 'the account' => [''];
        yield 'the account, dotted' => ['.'];
        yield 'scratch itself' => ['scratch'];
        yield 'scratch itself, by its real path' => ['conversations/'.self::CONVERSATION];
        yield 'conversations/' => ['conversations'];
        yield 'another conversation' => ['conversations/01936f8e-0000-7000-8000-000000000002'];
        yield 'hidden' => ['.cache'];
        yield 'a link' => ['scratch/lien'];
        yield 'through a link' => ['scratch/lien/plage'];
        yield 'out of the workspace' => ['../guard'];
    }

    public function testOutsideAConversationThereIsNoScratch(): void
    {
        $guard = new PathGuard($this->root, null);

        self::assertSame($this->root, $guard->resolveDirectory(''));
        self::assertSame($this->root, $guard->placeOf($this->root.'/photos'));
        $this->expectException(PathRefused::class);
        $guard->resolveDirectory('scratch');
    }

    public function testEachPathBelongsToItsPlace(): void
    {
        $guard = $this->guard();
        $workDirectory = $this->root.'/conversations/'.self::CONVERSATION;

        self::assertTrue($guard->isPlace($this->root));
        self::assertTrue($guard->isPlace($workDirectory));
        self::assertFalse($guard->isPlace($this->root.'/photos'));
        self::assertSame($workDirectory, $guard->placeOf($workDirectory.'/sortie'));
        self::assertSame($workDirectory, $guard->placeOf($workDirectory));
        self::assertSame($this->root, $guard->placeOf($this->root.'/photos/plage'));
    }

    private function guard(): PathGuard
    {
        return new PathGuard($this->root, self::CONVERSATION);
    }
}
