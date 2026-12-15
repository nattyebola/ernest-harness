<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The files as the user sees them in the file manager: browse, send, download, create a folder, rename, move,
 * delete, keep a file of scratch/ in the account's files, download a folder as a zip.
 *
 * Two places, the same ones the model sees:
 * - scratch/: the conversation's work directory, deleted with it (only in a conversation's scope);
 * - the account's files: the user's root, shared by all their conversations.
 *
 * Every path goes through PathGuard, like the model's: no "../", no link out, no other conversation, and an entry
 * that is changed is reached without any link. Changing what is there (create, rename, move, delete, keep) is refused
 * in the documents shipped with Ernest (FileScope::readOnly()), and while a turn may be reading it: a turn of the conversation for scratch/, a turn of any of the account's
 * conversations for the account's files (each one sees them).
 *
 * Files through symfony/filesystem and symfony/finder; the zip through ZipStream-PHP.
 */
final readonly class WorkspaceFiles
{
    public const string MAX_SIZE = '20M';

    /** Entries listed per directory: an extracted archive may hold thousands. */
    public const int MAX_LISTED = 200;

    /** Largest zip, before compression: the account's files have no quota. */
    public const int MAX_ZIP_BYTES = 500 * 1024 * 1024;

    /** Files counted for the confirmation of a folder's deletion ("more than 1000" beyond). */
    public const int MAX_COUNTED = 1000;

    /**
     * Image types the file manager may show in the page, read from the content (never the name). Never SVG: it can
     * carry scripts.
     */
    public const array PREVIEW_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** Names never created at the account's root: the work directories, and the alias that would hide the folder. */
    private const array RESERVED = [PathGuard::CONVERSATIONS, PathGuard::SCRATCH];

    private const int MAX_NAME_LENGTH = 100;

    public function __construct(
        private Workspace $workspace,
        private ValidatorInterface $validator,
        private SluggerInterface $slugger,
        private Filesystem $filesystem,
        private TurnRepository $turns,
        private Library $library,
    ) {
    }

    /**
     * The entries of a directory ("" for the account's root, "scratch", "scratch/out", "photos"): folders first, then
     * files, in natural order.
     *
     * @throws FileRefused when the directory is not one the user may open
     */
    public function browse(FileScope $scope, string $directory): FileListing
    {
        $guard = $this->guard($scope);
        $absolute = $this->directory($guard, $directory);

        $entries = [];
        foreach ($this->finder($guard, $absolute)->depth(0) as $entry) {
            $entries[] = $this->entry($guard, $entry);
        }
        usort($entries, static fn (WorkspaceEntry $a, WorkspaceEntry $b): int => $a->directory === $b->directory
            ? strnatcasecmp($a->name(), $b->name())
            : ($a->directory ? -1 : 1));

        return new FileListing(\array_slice($entries, 0, self::MAX_LISTED), \count($entries));
    }

    /**
     * Every folder of a place ("" or "scratch"), the place first: the destinations of "Move to".
     *
     * @return list<string>
     */
    public function directories(FileScope $scope, string $place): array
    {
        $guard = $this->guard($scope);
        $absolute = $this->directory($guard, $place);

        $directories = [];
        foreach ($this->finder($guard, $absolute)->directories() as $entry) {
            $directories[] = $guard->relative($entry->getPathname());
        }
        natcasesort($directories);

        // The place as given ("" or "scratch"): relative() would name the account's root ".".
        return [$place, ...\array_slice(array_values($directories), 0, self::MAX_LISTED)];
    }

    /**
     * How many files a conversation's scratch/ holds (the header's "Files" button), hidden ones never.
     */
    public function countOf(Conversation $conversation): int
    {
        $guard = $this->guard(FileScope::of($conversation));
        $workDirectory = $guard->workDirectory() ?? throw new \LogicException('A conversation always has a work directory.');

        return $this->finder($guard, $workDirectory)->files()->count();
    }

    /**
     * Absolute path of a file to download, or null when the path is not a visible regular file.
     */
    public function resolveDownload(FileScope $scope, string $path): ?string
    {
        try {
            $file = $this->guard($scope)->resolve($path);
        } catch (PathRefused|FileRefused) {
            return null;
        }

        return is_file($file) ? $file : null;
    }

    /**
     * A file to show as an image in the page: its absolute path and its type as read from its content, or null when
     * it is not downloadable or not one of PREVIEW_TYPES (an .html renamed .png is refused).
     *
     * @return array{file: string, type: string}|null
     */
    public function resolvePreview(FileScope $scope, string $path): ?array
    {
        $file = $this->resolveDownload($scope, $path);
        $type = null === $file ? null : MimeTypes::getDefault()->guessMimeType($file);

        return null !== $file && \in_array($type, self::PREVIEW_TYPES, true) ? ['file' => $file, 'type' => $type] : null;
    }

    /**
     * Stores a file sent by the user in a directory of the scope and returns its path as the model sees it
     * ("scratch/notes.txt"). Allowed during a turn: it never replaces anything. Never in a read-only scope.
     *
     * @throws FileRefused
     */
    public function store(FileScope $scope, UploadedFile $upload, string $directory): string
    {
        $this->assertWritable($scope);
        $this->check($upload);

        $guard = $this->guard($scope);
        $target = $this->directory($guard, $directory);
        $name = $this->claimFreeName($target, $this->safeName($upload->getClientOriginalName()));
        try {
            // Replaces the empty file that claimed the name.
            $upload->move($target, $name);
        } catch (\Throwable $e) {
            $this->filesystem->remove($target.'/'.$name);

            throw $e;
        }

        return $guard->relative($target.'/'.$name);
    }

    /**
     * Removes what store() just wrote for a message that was not sent after all. Allowed during a turn, unlike
     * delete(): no turn knows these files.
     *
     * @param list<string> $paths as returned by store()
     */
    public function discard(FileScope $scope, array $paths): void
    {
        $guard = $this->guard($scope);
        foreach ($paths as $path) {
            try {
                $this->filesystem->remove($guard->resolveEntry($path));
            } catch (PathRefused|IOException) {
                // Gone meanwhile, or not removable: the send's own error matters more.
            }
        }
    }

    /**
     * Refuses an upload store() would refuse, without writing anything: lets a caller check every file before
     * creating what they belong to (NewConversation).
     *
     * @throws FileRefused
     */
    public function check(UploadedFile $upload): void
    {
        if (!$upload->isValid()) {
            // UPLOAD_ERR_INI_SIZE and UPLOAD_ERR_FORM_SIZE: over the PHP limit (Caddyfile php_ini).
            throw new FileRefused(\in_array($upload->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? 'files.too_large' : 'files.upload_failed', ['name' => $upload->getClientOriginalName(), 'max' => self::MAX_SIZE]);
        }
        if (\count($this->validator->validate($upload, new File(maxSize: self::MAX_SIZE))) > 0) {
            throw new FileRefused('files.too_large', ['name' => $upload->getClientOriginalName(), 'max' => self::MAX_SIZE]);
        }
    }

    /**
     * Creates a folder in a directory, under an upload's name rules (ASCII, no spaces). Returns its path.
     *
     * @throws FileRefused
     */
    public function createDirectory(FileScope $scope, string $parent, string $typedName): string
    {
        $guard = $this->guard($scope);
        $target = $this->directory($guard, $parent);
        $this->assertChangeable($scope, $guard, $target);
        $name = $this->safeDirectoryName($guard, $target, $typedName);

        if (!$this->claim($target.'/'.$name, true)) {
            throw new FileRefused($this->filesystem->exists($target.'/'.$name) || is_link($target.'/'.$name) ? 'files.name_taken' : 'files.action_failed', ['name' => $name]);
        }

        return $guard->relative($target.'/'.$name);
    }

    /**
     * Deletes a file, or a folder with everything in it, for good. Links inside are removed, never followed.
     *
     * @throws FileRefused
     */
    public function delete(FileScope $scope, string $path): void
    {
        $guard = $this->guard($scope);
        $entry = $this->changeableEntry($scope, $guard, $path);

        try {
            $this->filesystem->remove($entry);
        } catch (IOException) {
            throw new FileRefused('files.action_failed', ['name' => $path]);
        }
    }

    /**
     * How many files deleting a folder would remove, hidden ones included (they go too), counted up to
     * MAX_COUNTED + 1: the confirmation says "more than MAX_COUNTED" beyond.
     */
    public function countFiles(FileScope $scope, string $path): int
    {
        try {
            $folder = $this->guard($scope)->resolveEntry($path);
        } catch (PathRefused) {
            return 0;
        }
        if (!is_dir($folder)) {
            return 1;
        }

        $count = 0;
        foreach (Finder::create()->in($folder)->ignoreDotFiles(false)->ignoreVCS(false)->ignoreUnreadableDirs()->files() as $ignored) {
            if (++$count > self::MAX_COUNTED) {
                break;
            }
        }

        return $count;
    }

    /**
     * Copies a file of scratch/ to the account's root, where every conversation sees it, under an upload's rules
     * (size, ASCII name, never an overwrite). scratch/ keeps its file: the model's paths stay right.
     * Returns the copy's path ("notes.txt").
     *
     * @throws FileRefused
     */
    public function keep(Conversation $conversation, string $path): string
    {
        $scope = FileScope::of($conversation);
        $guard = $this->guard($scope);
        $root = $guard->resolve('.');
        // The copy changes the account's files: refused during any of its turns.
        $this->assertChangeable($scope, $guard, $root);
        $file = $this->changeableEntry($scope, $guard, $path);
        if (!is_file($file)) {
            throw new FileRefused('files.not_found', ['name' => $path]);
        }
        if ($guard->placeOf($file) === $root) {
            throw new FileRefused('files.already_kept', ['name' => $path]);
        }
        if (\count($this->validator->validate($file, new File(maxSize: self::MAX_SIZE))) > 0) {
            throw new FileRefused('files.too_large', ['name' => $path, 'max' => self::MAX_SIZE]);
        }

        $copy = $root.'/'.$this->claimFreeName($root, $this->safeName(basename($file)));
        try {
            // Over the empty file that claimed the name, newer than the original: overwritten on purpose.
            $this->filesystem->copy($file, $copy, overwriteNewerFiles: true);
        } catch (IOException) {
            $this->filesystem->remove($copy);

            throw new FileRefused('files.action_failed', ['name' => $path]);
        }

        return $guard->relative($copy);
    }

    /**
     * Renames a file or a folder in its own directory, under an upload's name rules (ASCII, no spaces); never
     * overwrites. Returns the new path.
     *
     * @throws FileRefused
     */
    public function rename(FileScope $scope, string $path, string $newName): string
    {
        $guard = $this->guard($scope);
        $entry = $this->changeableEntry($scope, $guard, $path);
        $parent = \dirname($entry);
        if (is_dir($entry)) {
            $name = $this->safeDirectoryName($guard, $parent, $newName);
        } else {
            // Nothing usable typed (blank, or only characters the slugger drops): safeName() would invent "file".
            if ('' === $this->slugger->slug(pathinfo(trim($newName), \PATHINFO_FILENAME))->toString()) {
                throw new FileRefused('files.name_invalid');
            }
            $name = $this->safeName(trim($newName));
            $this->assertNotReserved($guard, $parent, $name);
        }

        $target = $parent.'/'.$name;
        if ($target === $entry) {
            return $guard->relative($entry);
        }
        if (!$this->claim($target, is_dir($entry))) {
            throw new FileRefused('files.name_taken', ['name' => $name]);
        }

        return $this->moveTo($guard, $entry, $target, $path);
    }

    /**
     * Moves a file or a folder into another folder of the same place, under the same name ("-2" when taken). Returns
     * the new path.
     *
     * @throws FileRefused
     */
    public function move(FileScope $scope, string $path, string $directory): string
    {
        $guard = $this->guard($scope);
        $entry = $this->changeableEntry($scope, $guard, $path);
        $target = $this->directory($guard, $directory);
        if ($guard->placeOf($target) !== $guard->placeOf($entry)) {
            throw new FileRefused('files.move_other_place', ['name' => $path]);
        }
        if ($target === $entry || str_starts_with($target, $entry.'/')) {
            throw new FileRefused('files.move_into_itself', ['name' => $path]);
        }
        if (\dirname($entry) === $target) {
            return $guard->relative($entry);
        }

        $name = basename($entry);
        $this->assertNotReserved($guard, $target, $name);

        return $this->moveTo($guard, $entry, $target.'/'.$this->claimFreeName($target, $name, is_dir($entry)), $path);
    }

    /**
     * The content of a folder ("" for the account's root, "scratch") as a zip, checked before its first byte: visible
     * files and folders only (no hidden entry, no link, never conversations/), MAX_ZIP_BYTES at most. The archive
     * holds the folder itself ("photos/…"), named after it.
     *
     * @throws FileRefused
     */
    public function zip(FileScope $scope, string $directory): ZipPlan
    {
        $guard = $this->guard($scope);
        $folder = $this->directory($guard, $directory);
        $name = $guard->isPlace($folder) ? null : basename($folder);

        $entries = [];
        $bytes = 0;
        foreach ($this->finder($guard, $folder)->sortByName(true) as $entry) {
            $inside = (null === $name ? '' : $name.'/').str_replace(\DIRECTORY_SEPARATOR, '/', $entry->getRelativePathname());
            if ($entry->isDir()) {
                $entries[] = ['name' => $inside.'/', 'file' => null];
                continue;
            }
            if (!$entry->isReadable()) {
                // "chmod 000" in the jail: the zip would break halfway through, after its headers were sent.
                continue;
            }
            $bytes += $entry->getSize() ?: 0;
            if ($bytes > self::MAX_ZIP_BYTES) {
                throw new FileRefused('files.zip_too_large', ['name' => $guard->relative($folder), 'max' => self::MAX_ZIP_BYTES / 1024 / 1024]);
            }
            $entries[] = ['name' => $inside, 'file' => $entry->getPathname()];
        }
        if ([] === $entries) {
            throw new FileRefused('files.zip_empty', ['name' => $guard->relative($folder)]);
        }

        $place = $guard->placeOf($folder) === $guard->workDirectory() ? PathGuard::SCRATCH : '';

        return new ZipPlan($name, $scope->shelf instanceof LibraryShelf ? ZipPlan::LIBRARY : $place, $entries, $bytes);
    }

    /**
     * Whether the user may change a place now ("" or "scratch"): not while a turn may be reading it. The library has no
     * such wait: every account reads it, and one of them is often at work; a command then finds the document gone.
     */
    public function changeableNow(FileScope $scope, string $place): bool
    {
        if ($scope->shelf instanceof LibraryShelf) {
            return !$scope->readOnly();
        }
        if ($scope->conversation instanceof Conversation && PathGuard::SCRATCH === $place) {
            return !$this->turns->hasActiveIn($scope->conversation);
        }

        return !$this->turns->hasActiveOf($this->ownerOf($scope));
    }

    /**
     * @throws FileRefused
     */
    private function assertChangeable(FileScope $scope, PathGuard $guard, string $absolute): void
    {
        $this->assertWritable($scope);
        $place = $guard->placeOf($absolute) === $guard->workDirectory() ? PathGuard::SCRATCH : '';
        if (!$this->changeableNow($scope, $place)) {
            throw new FileRefused('files.turn_running');
        }
    }

    /**
     * @throws FileRefused
     */
    private function assertWritable(FileScope $scope): void
    {
        if ($scope->readOnly()) {
            throw new FileRefused('files.read_only');
        }
    }

    /**
     * @throws FileRefused
     */
    private function changeableEntry(FileScope $scope, PathGuard $guard, string $path): string
    {
        try {
            $entry = $guard->resolveEntry($path);
        } catch (PathRefused) {
            throw new FileRefused('files.not_found', ['name' => $path]);
        }
        $this->assertChangeable($scope, $guard, $entry);

        return $entry;
    }

    /**
     * @throws FileRefused
     */
    private function directory(PathGuard $guard, string $directory): string
    {
        try {
            return $guard->resolveDirectory($directory);
        } catch (PathRefused) {
            throw new FileRefused('files.folder_not_found', ['name' => $directory]);
        }
    }

    /**
     * Moves the entry over the empty file or folder that claimed the target's name (claim()).
     *
     * @throws FileRefused
     */
    private function moveTo(PathGuard $guard, string $entry, string $target, string $path): string
    {
        try {
            $this->filesystem->rename($entry, $target, overwrite: true);
        } catch (IOException) {
            $this->filesystem->remove($target);

            throw new FileRefused('files.action_failed', ['name' => $path]);
        }

        return $guard->relative($target);
    }

    /**
     * @throws FileRefused
     */
    private function assertNotReserved(PathGuard $guard, string $parent, string $name): void
    {
        if ($parent === $guard->resolve('.') && \in_array(strtolower($name), self::RESERVED, true)) {
            throw new FileRefused('files.name_reserved', ['name' => $name]);
        }
    }

    /**
     * @throws FileRefused the shelf has no folder
     */
    private function guard(FileScope $scope): PathGuard
    {
        if ($scope->shelf instanceof LibraryShelf) {
            return new PathGuard($this->library->directoryOf($scope->shelf) ?? throw new FileRefused('files.folder_not_found', ['name' => $scope->shelf->value]), null);
        }
        $owner = $this->ownerOf($scope);

        return $scope->conversation instanceof Conversation
            ? $this->workspace->guardFor($owner, $scope->conversation->getId())
            : $this->workspace->accountGuard($owner);
    }

    private function ownerOf(FileScope $scope): User
    {
        return $scope->owner ?? throw new \LogicException('Only the library has no owner.');
    }

    /**
     * What the user sees of a directory: no hidden entry, no link (neither listed nor followed); at the account's
     * root, neither conversations/ (the work directories) nor a real "scratch", which the alias hides.
     */
    private function finder(PathGuard $guard, string $directory): Finder
    {
        $finder = Finder::create()
            ->in($directory)
            ->ignoreDotFiles(true)
            // Version control directories are listed like any other: the user's own projects.
            ->ignoreVCS(false)
            ->ignoreUnreadableDirs()
            // Files and folders only: a FIFO or a socket the model made would block or break a zip.
            ->filter(static fn (SplFileInfo $entry): bool => !$entry->isLink() && ($entry->isDir() || $entry->isFile()));
        if ($directory === $guard->resolve('.')) {
            // At the root only: "photos/scratch" is a folder of the user's like any other (exclude() prunes at every depth).
            $finder->filter(static fn (SplFileInfo $entry): bool => '' !== $entry->getRelativePath() || !\in_array($entry->getFilename(), self::RESERVED, true), true);
        }

        return $finder;
    }

    private function entry(PathGuard $guard, SplFileInfo $entry): WorkspaceEntry
    {
        $directory = $entry->isDir();

        return new WorkspaceEntry($guard->relative($entry->getPathname()), $directory, $directory ? 0 : ($entry->getSize() ?: 0), $entry->getMTime() ?: 0);
    }

    /**
     * ASCII name without spaces ("Exposé volcans.PDF" → "Expose-volcans.pdf"): small models mangle
     * spaces and accents in command arguments. Never hidden, never a reserved name.
     */
    private function safeName(string $clientName): string
    {
        $extension = strtolower($this->slugger->slug(pathinfo($clientName, \PATHINFO_EXTENSION))->toString());
        $base = $this->slugger->slug(pathinfo($clientName, \PATHINFO_FILENAME))->truncate(self::MAX_NAME_LENGTH)->toString();
        // Without extension, a reserved name would collide with the work directories or be hidden by the alias.
        if ('' === $base || (\in_array(strtolower($base), self::RESERVED, true) && '' === $extension)) {
            $base = 'file';
        }

        return '' === $extension ? $base : $base.'.'.$extension;
    }

    /**
     * A folder's name: the whole typed name made ASCII without spaces ("Mes photos 2024" → "Mes-photos-2024").
     *
     * @throws FileRefused
     */
    private function safeDirectoryName(PathGuard $guard, string $parent, string $typedName): string
    {
        $name = $this->slugger->slug(trim($typedName))->truncate(self::MAX_NAME_LENGTH)->toString();
        if ('' === $name) {
            throw new FileRefused('files.name_invalid');
        }
        $this->assertNotReserved($guard, $parent, $name);

        return $name;
    }

    /**
     * Never overwrites: "notes.txt" exists → "notes-2.txt", then "notes-3.txt"…. The name is claimed, not only looked
     * for: an empty file (or folder) is created in its place, which only one request can do, and the caller replaces
     * it with the real one. Two uploads of the same name at the same moment get two names.
     */
    private function claimFreeName(string $directory, string $name, bool $folder = false): string
    {
        $extension = $folder ? '' : pathinfo($name, \PATHINFO_EXTENSION);
        $base = '' === $extension ? $name : substr($name, 0, -\strlen($extension) - 1);
        $candidate = $name;
        for ($i = 2; !$this->claim($directory.'/'.$candidate, $folder); ++$i) {
            // Refused although nothing is there (disk full, quota, read-only, folder removed): the next name would be
            // refused too, endlessly.
            $taken = $directory.'/'.$candidate;
            if (!$this->filesystem->exists($taken) && !is_link($taken)) {
                throw new FileRefused('files.action_failed', ['name' => $name]);
            }
            $candidate = $base.'-'.$i.('' === $extension ? '' : '.'.$extension);
        }

        return $candidate;
    }

    /**
     * Creates an empty file or folder at this path, only if nothing is there (a link counts): the atomic test-and-create
     * Filesystem does not offer (its dumpFile() and mkdir() overwrite or accept what exists), hence the native calls.
     */
    private function claim(string $path, bool $folder): bool
    {
        if ($folder) {
            return @mkdir($path, 0o775);
        }
        $handle = @fopen($path, 'x');
        if (false === $handle) {
            return false;
        }
        fclose($handle);

        return true;
    }
}
