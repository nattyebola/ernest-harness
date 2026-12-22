<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Conversation;
use App\Entity\User;
use App\Security\ConversationAccess;
use App\Workspace\FileListing;
use App\Workspace\FileRefused;
use App\Workspace\FileScope;
use App\Workspace\LibraryShelf;
use App\Workspace\PathGuard;
use App\Workspace\WorkspaceFiles;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\LiveResponse;

/**
 * A file manager like a computer's: places, a
 * breadcrumb, folders to open, per entry a menu (download, rename, move, keep, zip, delete), a new folder, a drop zone
 * that sends as soon as files are chosen, and a zip of the current folder.
 *
 * Three uses:
 * - in a conversation (modal of the conversation page): "This conversation" (scratch/) and "My files";
 *   <twig:FileManager id="file-manager" :conversationId="conversation.id.toRfc4122" />
 * - on the "My files" page (/files): the account's files only; <twig:FileManager id="file-manager" />
 * - in the admin section "Library": the admins' documents, and those shipped with Ernest, read-only;
 *   <twig:FileManager id="file-manager" library />
 *
 * Every change is a Live action, confirmed in its row when it deletes (the page's Bootstrap modal cannot open over
 * this one). Re-rendered by the worker's signals (live_render) and after an upload from the composer (files:changed).
 */
#[AsLiveComponent]
final class FileManager
{
    use DefaultActionTrait;

    /** Input name of the file field (several files: "files[]"). */
    public const string INPUT = 'files';

    /** Signed by Live Components: the browser cannot point the manager at another conversation. "" on /files. */
    #[LiveProp]
    public string $conversationId = '';

    /** The library instead of the account's files: admins only (scope()). Signed, like the conversation. */
    #[LiveProp]
    public bool $library = false;

    /** The shelf of the library shown. Set by open(). */
    #[LiveProp]
    public LibraryShelf $shelf = LibraryShelf::Admin;

    /** The folder shown: "" (my files), "scratch", or a folder inside one ("scratch/out", "photos"). Set by the actions. */
    #[LiveProp]
    public ?string $directory = null;

    /** Incremented after each upload: a new id makes the browser replace the file input, emptied. */
    #[LiveProp]
    public int $uploads = 0;

    /** Whether the new folder field is open. */
    #[LiveProp]
    public bool $creating = false;

    #[LiveProp(writable: true)]
    public string $folderName = '';

    /** The entry whose name is being edited (its path). */
    #[LiveProp]
    public ?string $renaming = null;

    #[LiveProp(writable: true)]
    public string $newName = '';

    /** The entry being moved (its path), and where to. */
    #[LiveProp]
    public ?string $moving = null;

    #[LiveProp(writable: true)]
    public string $moveTarget = '';

    /** The entry whose deletion awaits its confirmation (its path). */
    #[LiveProp]
    public ?string $deleting = null;

    /** @var list<array{message: string, parameters: array<string, string|int>}> What the last action did (this render only). */
    public array $done = [];

    /** @var list<FileRefused> What the last action refused (this render only). */
    public array $failed = [];

    /** @var list<FileRefused> Files the last upload refused (this render only): the drop zone is marked invalid. */
    public array $refused = [];

    /** Why the name typed in the open field (rename or new folder) was refused (this render only). */
    public ?FileRefused $nameRefused = null;

    private ?FileScope $scope = null;

    /** @var array{?string, array{string, FileListing}}|null */
    private ?array $listed = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Security $security,
        private readonly WorkspaceFiles $files,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->scope();
        $this->leaveMissingShelf();
    }

    /**
     * Opens a place or a folder (breadcrumb, a folder's row), in another shelf of the library when one is named (its
     * tab); whatever was being edited closes.
     */
    #[LiveAction]
    public function open(#[LiveArg] string $path, #[LiveArg] string $shelf = ''): void
    {
        $this->close();
        $previous = $this->shelf;
        $this->shelf = LibraryShelf::tryFrom($shelf) ?? $this->shelf;
        $this->scope = null;
        try {
            $this->files->browse($this->scope(), $path);
            $this->directory = $path;
        } catch (FileRefused $refused) {
            $this->failed[] = $refused;
            // Refused, nothing changes: the folder shown is one of the previous shelf.
            $this->shelf = $previous;
            $this->scope = null;
        }
    }

    /**
     * Stores the chosen (or dropped) files in the folder shown, as soon as they are chosen.
     */
    #[LiveAction]
    public function upload(Request $request): void
    {
        foreach ($request->files->all(self::INPUT) as $upload) {
            if (!$upload instanceof UploadedFile) {
                continue;
            }
            try {
                $this->done[] = ['message' => 'files.stored', 'parameters' => ['path' => $this->files->store($this->scope(), $upload, $this->getFolder())]];
            } catch (FileRefused $refused) {
                $this->refused[] = $refused;
            }
        }
        ++$this->uploads;
        // Read by getFolder() before the files were stored: listed again for the render.
        $this->listed = null;
    }

    #[LiveAction]
    public function newFolder(): void
    {
        $this->close();
        $this->creating = true;
    }

    /**
     * Refused name: the field stays open with the reason; anything else closes it.
     */
    #[LiveAction]
    public function createFolder(): void
    {
        try {
            $this->done[] = ['message' => 'files.folder_created', 'parameters' => ['path' => $this->files->createDirectory($this->scope(), $this->getFolder(), $this->folderName)]];
            $this->close();
        } catch (FileRefused $refused) {
            $this->refuseName($refused);
        }
    }

    /**
     * Opens the rename field of an entry (one at a time), filled with its current name.
     */
    #[LiveAction]
    public function editName(#[LiveArg] string $path): void
    {
        $this->close();
        $this->renaming = $path;
        $this->newName = basename($path);
    }

    #[LiveAction]
    public function rename(): void
    {
        if (null === $this->renaming) {
            return;
        }
        try {
            $this->done[] = ['message' => 'files.renamed', 'parameters' => ['path' => $this->files->rename($this->scope(), $this->renaming, $this->newName)]];
            $this->close();
        } catch (FileRefused $refused) {
            $this->refuseName($refused);
        }
    }

    /**
     * Opens "Move to" for an entry, its current folder chosen.
     */
    #[LiveAction]
    public function askMove(#[LiveArg] string $path): void
    {
        $this->close();
        $this->moving = $path;
        $this->moveTarget = $this->getFolder();
    }

    #[LiveAction]
    public function move(): void
    {
        if (null === $this->moving) {
            return;
        }
        try {
            $this->done[] = ['message' => 'files.moved', 'parameters' => ['path' => $this->files->move($this->scope(), $this->moving, $this->moveTarget)]];
        } catch (FileRefused $refused) {
            $this->failed[] = $refused;
        }
        $this->close();
    }

    #[LiveAction]
    public function askDelete(#[LiveArg] string $path): void
    {
        $this->close();
        $this->deleting = $path;
    }

    #[LiveAction]
    public function delete(): void
    {
        if (null === $this->deleting) {
            return;
        }
        try {
            $this->files->delete($this->scope(), $this->deleting);
            $this->done[] = ['message' => 'files.deleted', 'parameters' => ['path' => $this->deleting]];
        } catch (FileRefused $refused) {
            $this->failed[] = $refused;
        }
        $this->close();
    }

    /**
     * A copy of a scratch/ file in my files; the menu stays where it was.
     */
    #[LiveAction]
    public function keepFile(#[LiveArg] string $path): void
    {
        $conversation = $this->scope()->conversation;
        if (!$conversation instanceof Conversation) {
            return;
        }
        try {
            $this->done[] = ['message' => 'files.kept', 'parameters' => ['path' => $this->files->keep($conversation, $path)]];
        } catch (FileRefused $refused) {
            $this->failed[] = $refused;
        }
    }

    /**
     * Checks the zip of a folder (the folder shown when $path is null), then has the browser download it from its
     * route, natively: a refusal (too large, empty) shows here instead of a broken download.
     */
    #[LiveAction]
    public function zip(#[LiveArg] ?string $path = null): ?LiveResponse
    {
        $path ??= $this->getFolder();
        try {
            $this->files->zip($this->scope(), $path);
        } catch (FileRefused $refused) {
            $this->failed[] = $refused;

            return null;
        }

        return LiveResponse::downloadUrl($this->url('zip', $path));
    }

    public function downloadUrl(string $path): string
    {
        return $this->url('download', $path);
    }

    public function previewUrl(string $path): string
    {
        return $this->url('preview', $path);
    }

    /**
     * Closes whatever field or confirmation is open.
     */
    #[LiveAction]
    public function cancel(): void
    {
        $this->close();
    }

    /**
     * Listening re-renders the manager, which lists the files again; the messages of an earlier action go away.
     */
    #[LiveListener(FilesButton::CHANGED)]
    public function refresh(): void
    {
        $this->done = [];
        $this->failed = [];
        $this->refused = [];
    }

    /**
     * The folder shown: the one set by the actions while it still exists, else the place's root (the model may have
     * removed it); by default, my files, in a conversation too.
     */
    public function getFolder(): string
    {
        return $this->listed()[0];
    }

    public function getListing(): FileListing
    {
        return $this->listed()[1];
    }

    /**
     * The place of the folder shown: "scratch" or "" (my files).
     */
    public function getPlace(): string
    {
        $directory = $this->directory ?? '';

        return $this->scope()->conversation instanceof Conversation && (PathGuard::SCRATCH === $directory || str_starts_with($directory, PathGuard::SCRATCH.'/')) ? PathGuard::SCRATCH : '';
    }

    /**
     * The places offered as tabs: both in a conversation, my files alone on /files, the shelves of the library (the
     * shipped one only when it holds something).
     *
     * @return list<array{id: string, path: string, shelf: string, label: string, icon: string, current: bool}>
     */
    public function getPlaces(): array
    {
        if ($this->library) {
            $shelves = array_values(array_filter([LibraryShelf::Admin, LibraryShelf::Ernest], $this->isOffered(...)));

            return array_map(fn (LibraryShelf $shelf): array => [
                'id' => $shelf->value,
                'path' => '',
                'shelf' => $shelf->value,
                'label' => $this->placeLabel('', $shelf),
                'icon' => LibraryShelf::Ernest === $shelf ? 'bi:shield-lock' : 'bi:folder2-open',
                'current' => $shelf === $this->shelf,
            ], $shelves);
        }

        return array_map(fn (string $place): array => [
            'id' => '' === $place ? 'account' : $place,
            'path' => $place,
            'shelf' => '',
            'label' => $this->placeLabel($place),
            'icon' => PathGuard::SCRATCH === $place ? 'bi:chat-left-text' : 'bi:folder2-open',
            'current' => $place === $this->getPlace(),
        ], $this->scope()->conversation instanceof Conversation ? ['', PathGuard::SCRATCH] : ['']);
    }

    /**
     * The name of the place shown (translation key).
     */
    public function getPlaceName(): string
    {
        return $this->placeLabel($this->getPlace(), $this->scope()->shelf);
    }

    /**
     * What the place shown is for (translation key).
     */
    public function getPlaceHelp(): string
    {
        $shelf = $this->scope()->shelf;
        if ($shelf instanceof LibraryShelf) {
            return 'files.library_'.$shelf->value.'.help';
        }

        return PathGuard::SCRATCH === $this->getPlace() ? 'files.scratch.help' : 'files.account.help';
    }

    /**
     * Nothing can be sent nor changed in the place shown, ever (not only during a turn: getChangeable()).
     */
    public function isReadOnly(): bool
    {
        return $this->scope()->readOnly();
    }

    /**
     * The breadcrumb: the place, then each folder down to the one shown.
     *
     * @return list<array{path: string, name: ?string}> name null: the place itself (translated by the template)
     */
    public function getCrumbs(): array
    {
        $directory = $this->getFolder();
        $place = $this->getPlace();
        $crumbs = [['path' => $place, 'name' => null]];
        $inside = '' === $place ? $directory : substr($directory, \strlen($place) + 1);
        $path = $place;
        foreach ('' === $inside ? [] : explode('/', $inside) as $segment) {
            $path = '' === $path ? $segment : $path.'/'.$segment;
            $crumbs[] = ['path' => $path, 'name' => $segment];
        }

        return $crumbs;
    }

    /**
     * The folders "Move to" offers: every folder of the place of the entry being moved.
     *
     * @return list<string>
     */
    public function getDestinations(): array
    {
        return null === $this->moving ? [] : $this->files->directories($this->scope(), $this->getPlace());
    }

    /**
     * How many files deleting the entry awaiting confirmation would remove (WorkspaceFiles::MAX_COUNTED + 1: more).
     */
    public function getDeletedCount(): int
    {
        return null === $this->deleting ? 0 : $this->files->countFiles($this->scope(), $this->deleting);
    }

    /**
     * False while a turn may read the place shown: create, rename, move, delete and keep wait for its end.
     */
    public function getChangeable(): bool
    {
        return $this->files->changeableNow($this->scope(), $this->getPlace());
    }

    /**
     * The folder shown and its listing, read once per render (keyed by $directory, which the actions change).
     *
     * @return array{string, FileListing}
     */
    private function listed(): array
    {
        if (null !== $this->listed && $this->listed[0] === $this->directory) {
            return $this->listed[1];
        }
        $directory = $this->directory ?? '';
        try {
            $listing = $this->files->browse($this->scope(), $directory);
        } catch (FileRefused) {
            $directory = $this->getPlace();
            $listing = $this->files->browse($this->scope(), $directory);
        }
        $this->listed = [$this->directory, [$directory, $listing]];

        return $this->listed[1];
    }

    /**
     * Also forgets the listing: an action may have read it (getFolder()) before changing the folder, and the render
     * must list it again.
     */
    private function close(): void
    {
        $this->listed = null;
        $this->creating = false;
        $this->folderName = '';
        $this->renaming = null;
        $this->newName = '';
        $this->moving = null;
        $this->moveTarget = '';
        $this->deleting = null;
    }

    /**
     * A name the user can fix (taken, nothing usable, reserved) keeps its field open with the reason; anything else
     * closes it and says why.
     */
    private function refuseName(FileRefused $refused): void
    {
        if (\in_array($refused->getMessage(), ['files.name_invalid', 'files.name_taken', 'files.name_reserved'], true)) {
            $this->nameRefused = $refused;

            return;
        }
        $this->failed[] = $refused;
        $this->close();
    }

    /**
     * The shipped shelf's folder may be gone since the page was rendered: back to the admins' one, which always exists,
     * forgetting what was open so that no action meant for the first reaches the second.
     */
    private function leaveMissingShelf(): void
    {
        if (!$this->library || LibraryShelf::Admin === $this->shelf) {
            return;
        }
        try {
            $this->files->browse($this->scope(), '');
        } catch (FileRefused) {
            $this->shelf = LibraryShelf::Admin;
            $this->scope = null;
            $this->directory = null;
            $this->close();
        }
    }

    private function isOffered(LibraryShelf $shelf): bool
    {
        try {
            return $shelf === $this->shelf || LibraryShelf::Admin === $shelf || $this->files->browse(FileScope::library($shelf), '')->total > 0;
        } catch (FileRefused) {
            return false;
        }
    }

    private function placeLabel(string $place, ?LibraryShelf $shelf = null): string
    {
        return 'files.place.'.($shelf instanceof LibraryShelf ? 'library_'.$shelf->value : (PathGuard::SCRATCH === $place ? 'scratch' : 'account'));
    }

    /**
     * The route of the scope that hands a file, or the zip of a folder, to the browser.
     *
     * @param 'download'|'preview'|'zip' $action
     */
    private function url(string $action, string $path): string
    {
        $scope = $this->scope();

        return match (true) {
            $scope->shelf instanceof LibraryShelf => $this->urls->generate('admin_library_'.$action, ['shelf' => $scope->shelf->value, 'path' => $path]),
            $scope->conversation instanceof Conversation => $this->urls->generate('chat_file_'.$action, ['id' => $scope->conversation->getId()->toRfc4122(), 'path' => $path]),
            default => $this->urls->generate('app_file_'.$action, ['path' => $path]),
        };
    }

    private function scope(): FileScope
    {
        if ($this->scope instanceof FileScope) {
            return $this->scope;
        }
        if ($this->library) {
            // Live requests go to /_components, outside the /admin access rule; #[IsGranted] on the class would close
            // the manager to every user.
            if (!$this->security->isGranted('ROLE_ADMIN')) {
                throw new AccessDeniedException();
            }

            return $this->scope = FileScope::library($this->shelf);
        }
        if ('' !== $this->conversationId) {
            return $this->scope = FileScope::of($this->conversation());
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $this->scope = FileScope::account($user);
    }

    private function conversation(): Conversation
    {
        return $this->access->get($this->conversationId);
    }
}
