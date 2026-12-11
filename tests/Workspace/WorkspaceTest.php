<?php

declare(strict_types=1);

namespace App\Tests\Workspace;

use App\Entity\User;
use App\Tests\Isolation\TestFiles;
use App\Workspace\PathRefused;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Workspace isolation: one folder per user, one working directory per conversation.
 * Paths are checked through guardFor(), as the files panel (WorkspaceFiles) does; the scope is set as
 * AgentTurnHandler would.
 */
final class WorkspaceTest extends TestCase
{
    private string $base;
    private WorkspaceScope $scope;
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->base = TestFiles::directory().'/harness-scope';
        new Filesystem()->mkdir($this->base);
        $this->scope = new WorkspaceScope();
        $this->workspace = new Workspace($this->base, $this->scope);
    }

    public function testWithoutUserTheSharedFolderIsUsed(): void
    {
        self::assertSame('_shared', $this->workspace->relativeRoot());
        self::assertSame($this->base.'/_shared', $this->workspace->root());
    }

    public function testEachUserHasHisOwnFolder(): void
    {
        $marie = $this->user(7);
        $paul = $this->user(8);
        new Filesystem()->dumpFile($this->base.'/users/7/secret.md', 'à Marie');

        $this->scope->enter($paul, Uuid::v7());
        self::assertSame('users/8', $this->workspace->relativeRoot());

        $guard = $this->workspace->guardFor($paul, Uuid::v7());
        foreach (['secret.md', '../7/secret.md', '../../users/7/secret.md', '../../_shared'] as $path) {
            try {
                $guard->resolve($path);
                self::fail(\sprintf('Paul must not reach "%s".', $path));
            } catch (PathRefused) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame($this->base.'/users/7/secret.md', $this->workspace->guardFor($marie, Uuid::v7())->resolve('secret.md'));
    }

    public function testAConversationSeesItsWorkDirectoryButNotTheOthers(): void
    {
        $marie = $this->user(7);
        $first = Uuid::v7();
        $second = Uuid::v7();

        $this->scope->enter($marie, $first);
        self::assertSame('scratch', $this->workspace->workDirectory(), 'The model never sees the UUID.');
        $script = $this->base.'/users/7/conversations/'.$first->toRfc4122().'/script.sh';
        self::assertDirectoryExists(\dirname($script), 'The work directory is created on first use.');
        new Filesystem()->dumpFile($script, 'echo brouillon');

        // Same conversation: the alias and the displayed path lead to the same file; no fallback from the root.
        $guard = $this->workspace->guardFor($marie, $first);
        self::assertSame($script, $guard->resolve('scratch/script.sh'));
        self::assertSame('scratch/script.sh', $guard->relative($guard->resolve('scratch/script.sh')));
        try {
            $guard->resolve('script.sh');
            self::fail('A path missing at the root is not looked up in scratch/ any more.');
        } catch (PathRefused) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(PathRefused::class);
        $this->workspace->guardFor($marie, $second)->resolve('conversations/'.$first->toRfc4122().'/script.sh');
    }

    public function testAFolderReplacedByASymlinkIsRefused(): void
    {
        $fs = new Filesystem();
        $fs->mkdir([$this->base.'/users', $this->base.'/ailleurs']);
        $fs->symlink($this->base.'/ailleurs', $this->base.'/users/7');
        $this->scope->enter($this->user(7), null);

        $this->expectException(\LogicException::class);
        $this->workspace->root();
    }

    public function testAFileToChangeIsReachedWithoutAnyLinkNorHiddenEntry(): void
    {
        $marie = $this->user(7);
        $conversation = Uuid::v7();
        $root = $this->base.'/users/7';
        $scratch = $root.'/conversations/'.$conversation->toRfc4122();
        $fs = new Filesystem();
        $fs->dumpFile($root.'/notes.txt', 'à garder');
        $fs->dumpFile($root.'/dossier/a.txt', 'a');
        $fs->dumpFile($root.'/.cache/secret', 'caché');
        $fs->dumpFile($scratch.'/brouillon.txt', 'b');
        $fs->symlink($root.'/notes.txt', $scratch.'/lien.txt');
        $fs->symlink($root.'/dossier', $scratch.'/vers-dossier');
        $guard = $this->workspace->guardFor($marie, $conversation);

        self::assertSame($root.'/notes.txt', $guard->resolveFile('notes.txt'));
        self::assertSame($root.'/dossier/a.txt', $guard->resolveFile('./dossier/a.txt'));
        self::assertSame($scratch.'/brouillon.txt', $guard->resolveFile('scratch/brouillon.txt'));

        // resolve() follows links: deleting "scratch/lien.txt" through it would delete notes.txt.
        self::assertSame($root.'/notes.txt', $guard->resolve('scratch/lien.txt'));
        foreach (['scratch/lien.txt', 'scratch/vers-dossier/a.txt', '.cache/secret', 'dossier', 'scratch', '.', 'absent.txt', '../8/x.txt'] as $path) {
            try {
                $guard->resolveFile($path);
                self::fail(\sprintf('"%s" must not be changeable.', $path));
            } catch (PathRefused) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
