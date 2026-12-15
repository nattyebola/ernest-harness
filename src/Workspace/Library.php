<?php

declare(strict_types=1);

namespace App\Workspace;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Uid\Uuid;

/**
 * The library: reference documents the model reads at /library and nobody writes to from a conversation. Admins manage
 * theirs in the section "Library"; users have no page for them, but the agent may quote them: never a secret there.
 *
 * Every account gets the admins' documents. A conversation without an account (an eval trial, agent:chat without
 * --user) gets its own library instead, if it has one: an eval's result never depends on what this installation holds.
 */
final readonly class Library
{
    /** Lines of outline() at most: it goes with every model call. */
    public const int MAX_LINES = 60;

    public function __construct(
        private Workspace $workspace,
        private WorkspaceScope $scope,
        #[Autowire(param: 'app.library_dir')]
        private string $shipped,
    ) {
    }

    /**
     * The folder of a shelf for the current scope, null when it does not exist.
     */
    public function directoryOf(LibraryShelf $shelf): ?string
    {
        $directory = LibraryShelf::Ernest === $shelf ? $this->shipped : $this->adminDirectory();
        // A real path, as PathGuard wants its root.
        $real = realpath($directory);

        return false === $real || !is_dir($real) ? null : $real;
    }

    /**
     * What the sandbox shows at /library/admin, relative to the workspace ("_library"); null: nothing.
     */
    public function relativeRoot(): ?string
    {
        $directory = $this->directoryOf(LibraryShelf::Admin);

        return null === $directory ? null : $this->workspace->relative($directory);
    }

    /**
     * What the model is told it can read, one path per line as it sees them: every document, or past MAX_LINES every
     * first-level folder with its number of files. Empty without any document.
     *
     * @return list<string>
     *
     * @phpstan-impure the documents change between two calls
     */
    public function outline(): array
    {
        $files = [];
        $folders = [];
        foreach (LibraryShelf::cases() as $shelf) {
            $directory = $this->directoryOf($shelf);
            if (null === $directory) {
                continue;
            }
            // Same entries as the file manager's: no hidden file, no link.
            foreach (new Finder()->in($directory)->ignoreUnreadableDirs()->files()->filter(static fn (\SplFileInfo $file): bool => !$file->isLink())->sortByName(true) as $file) {
                $path = $file->getRelativePathname();
                $files[] = $shelf->jailPath().'/'.$path;
                $folder = $shelf->jailPath().'/'.(str_contains($path, '/') ? strstr($path, '/', true).'/' : '');
                $folders[$folder] = ($folders[$folder] ?? 0) + 1;
            }
        }
        if (\count($files) <= self::MAX_LINES) {
            return $files;
        }

        $lines = array_map(static fn (string $folder, int $count): string => \sprintf('%s (%d)', $folder, $count), array_keys($folders), $folders);

        return \count($lines) <= self::MAX_LINES ? $lines : [...\array_slice($lines, 0, self::MAX_LINES), '…'];
    }

    private function adminDirectory(): string
    {
        $conversation = $this->scope->conversationId();
        if ($conversation instanceof Uuid && !$this->scope->user() instanceof \App\Entity\User) {
            return $this->workspace->trialLibraryOf($conversation);
        }

        return $this->workspace->library();
    }
}
