<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Confinement of user-supplied paths: the security boundary of the files panel (WorkspaceFiles).
 *
 * Plain PHP, no dependency nor autoloader: the sandbox mounts src/Workspace/ too, and its jail (App\Sandbox\Jail)
 * shares the CONVERSATIONS and SCRATCH names. The model's commands are confined by the jail's mounts, not by this
 * class.
 *
 * - root: the user's directory (real path, no link); nothing gets out of it, neither through "../" nor a link.
 * - conversations/{uuid}/: work directory of each conversation; only the current conversation's one is visible.
 *
 * The model never sees the UUID: the work directory is called "scratch/" both ways (received paths and displayed
 * paths, e.g. the "Attached file: scratch/x" line of an upload). So two forms coexist: the displayed path
 * (relative(), "scratch/x") and the real path on disk ("conversations/{uuid}/x").
 */
final readonly class PathGuard
{
    public const string CONVERSATIONS = 'conversations';
    public const string SCRATCH = 'scratch';

    public function __construct(
        private string $root,
        private ?string $conversationId,
    ) {
        if (realpath($root) !== $root) {
            throw new \LogicException('The workspace root must be a real path, without symbolic links.');
        }
    }

    /**
     * Absolute, real and visible path of an existing file or directory.
     */
    public function resolve(string $relativePath): string
    {
        // Never trimmed: "a.txt " is another file than "a.txt", and acting on one for the other would be wrong.
        if ('' === $relativePath || '.' === $relativePath || '/' === $relativePath) {
            return $this->root;
        }

        // canonicalize neutralizes "../"; realpath() then follows symbolic links.
        // Both checks are needed: a link in the workspace can point anywhere.
        $candidate = $this->join($relativePath);
        $real = realpath($candidate);

        if (false === $real) {
            if (!$this->inside($candidate)) {
                throw new PathRefused(\sprintf('"%s" is outside the workspace.', $relativePath));
            }
            throw new PathRefused(\sprintf('"%s" does not exist.', $relativePath));
        }

        if (!$this->inside($real) || !$this->isVisible($real)) {
            throw new PathRefused(\sprintf('"%s" is outside the workspace.', $relativePath));
        }

        return $real;
    }

    /**
     * Absolute path of a visible regular file the user may change (delete, rename, keep): reached without any link
     * (resolve() follows them, so deleting through a link would delete what it points to) nor hidden entry (the
     * panel lists neither).
     */
    public function resolveFile(string $relativePath): string
    {
        $real = $this->reachedWithoutLink($relativePath);
        if (!is_file($real) || $this->isHidden($real)) {
            throw new PathRefused(\sprintf('"%s" is not a file of the workspace.', $relativePath));
        }

        return $real;
    }

    /**
     * Absolute path of a directory the user may open, upload into or move into: a place itself (the account's root,
     * the work directory) or a visible directory inside one, reached without any link; never conversations/.
     */
    public function resolveDirectory(string $relativePath): string
    {
        $real = $this->reachedWithoutLink($relativePath);
        if (!is_dir($real) || $this->isHidden($real) || $this->isReserved($real)) {
            throw new PathRefused(\sprintf('"%s" is not a directory of the workspace.', $relativePath));
        }

        return $real;
    }

    /**
     * Absolute path of a file or directory the user may rename, move or delete: like resolveFile(), but a directory
     * too, never a place itself nor conversations/.
     */
    public function resolveEntry(string $relativePath): string
    {
        $real = $this->reachedWithoutLink($relativePath);
        if ((!is_file($real) && !is_dir($real)) || $this->isPlace($real) || $this->isHidden($real) || $this->isReserved($real)) {
            throw new PathRefused(\sprintf('"%s" is not an entry of the workspace.', $relativePath));
        }

        return $real;
    }

    /**
     * The account's root or the current conversation's work directory: what the user sees as a place.
     */
    public function isPlace(string $absolutePath): bool
    {
        return $absolutePath === $this->root || $absolutePath === $this->workDirectory();
    }

    /**
     * The place an absolute path is in: the work directory, else the account's root.
     */
    public function placeOf(string $absolutePath): string
    {
        $workDirectory = $this->workDirectory();

        return null !== $workDirectory && $this->contains($workDirectory, $absolutePath) ? $workDirectory : $this->root;
    }

    /**
     * resolve(), refused when realpath() followed a link anywhere along the path (the two forms then differ): deleting
     * or renaming through a link would act on what it points to.
     */
    private function reachedWithoutLink(string $relativePath): string
    {
        $real = $this->resolve($relativePath);
        if ($real !== $this->join($relativePath)) {
            throw new PathRefused(\sprintf('"%s" goes through a link.', $relativePath));
        }

        return $real;
    }

    /**
     * A hidden entry, or one inside a hidden directory: the panel lists neither. A place is never hidden.
     */
    private function isHidden(string $absolutePath): bool
    {
        return !$this->isPlace($absolutePath) && 1 === preg_match('#(^|/)\.#', $this->relative($absolutePath));
    }

    /**
     * conversations/ itself, at the account's root: its entries are the other conversations' work directories.
     */
    private function isReserved(string $absolutePath): bool
    {
        return $absolutePath === $this->root.'/'.self::CONVERSATIONS;
    }

    /**
     * False for the work directory of another conversation (and everything in it).
     */
    private function isVisible(string $absolutePath): bool
    {
        $conversations = $this->root.'/'.self::CONVERSATIONS;
        if (!str_starts_with($absolutePath, $conversations.'/')) {
            return true;
        }

        $workDirectory = $this->workDirectory();

        return null !== $workDirectory && $this->contains($workDirectory, $absolutePath);
    }

    /**
     * Work directory of the current conversation (absolute), null outside a conversation.
     */
    public function workDirectory(): ?string
    {
        return null === $this->conversationId ? null : $this->root.'/'.self::CONVERSATIONS.'/'.$this->conversationId;
    }

    /**
     * Path that can be shown to the user and the model: relative, without revealing the machine's tree,
     * the work directory under its short name "scratch".
     */
    public function relative(string $absolutePath): string
    {
        $workDirectory = $this->workDirectory();
        if (null !== $workDirectory && $this->contains($workDirectory, $absolutePath)) {
            return self::SCRATCH.substr($absolutePath, \strlen($workDirectory));
        }

        return $this->physical($absolutePath);
    }

    /**
     * Real path relative to the root ("conversations/{uuid}/x").
     */
    private function physical(string $absolutePath): string
    {
        if ($absolutePath === $this->root) {
            return '.';
        }

        return str_starts_with($absolutePath, $this->root.'/') ? substr($absolutePath, \strlen($this->root) + 1) : $absolutePath;
    }

    /**
     * Removes ".", ".." and extra "/" from an absolute path, without touching the disk.
     */
    private function canonicalize(string $absolutePath): string
    {
        $parts = [];
        foreach (explode('/', $absolutePath) as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }
            if ('..' === $part) {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/'.implode('/', $parts);
    }

    private function join(string $relativePath): string
    {
        $normalized = $this->normalize($relativePath);
        if (self::SCRATCH === $normalized || str_starts_with($normalized, self::SCRATCH.'/')) {
            $workDirectory = $this->workDirectory() ?? throw new PathRefused('scratch/ only exists in a conversation.');

            return $this->canonicalize($workDirectory.'/'.substr($normalized, \strlen(self::SCRATCH)));
        }

        return $this->canonicalize($this->root.'/'.$normalized);
    }

    /**
     * Without a leading "/" or "./": "/scratch/x", "./scratch/x" and "scratch/x" are the same path.
     */
    private function normalize(string $relativePath): string
    {
        $path = ltrim($relativePath, '/');
        while (str_starts_with($path, './')) {
            $path = ltrim(substr($path, 2), '/');
        }

        return $path;
    }

    private function inside(string $path): bool
    {
        return $this->contains($this->root, $path);
    }

    private function contains(string $directory, string $path): bool
    {
        return $path === $directory || str_starts_with($path, $directory.'/');
    }
}
