<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Where the files of each account and conversation live, on the harness side.
 *
 * Each user has their own directory (users/{id}/); without a user (console without --user), _shared/.
 * Inside, each conversation has a disposable work directory (conversations/{uuid}/, scripts, drafts),
 * deleted with it, that the model sees as scratch/. The model's commands are confined by the sandbox jail
 * (App\Sandbox\Jail), which receives relativeRoot(); the files panel is confined by PathGuard (guardFor()).
 * The root is computed on each call: the service is shared, the scope changes from one turn to the next.
 */
final readonly class Workspace
{
    public const string SHARED = '_shared';
    public const string CONVERSATIONS = PathGuard::CONVERSATIONS;
    /** The admins' reference documents (Library). */
    public const string LIBRARY = '_library';
    /** Ends the folder of an eval trial's own library, next to its work directory: hidden from the jail like it. */
    public const string TRIAL_LIBRARY_SUFFIX = '-library';

    private string $base;

    public function __construct(
        #[Autowire('%env(resolve:WORKSPACE_DIR)%')]
        string $base,
        private WorkspaceScope $scope,
    ) {
        $real = realpath($base);
        if (false === $real || !is_dir($real)) {
            throw new \LogicException(\sprintf('The workspace "%s" does not exist.', $base));
        }
        $this->base = $real;
    }

    /**
     * The user's directory (or the shared directory), without creating it.
     */
    public function directoryOf(?User $user): string
    {
        if (!$user instanceof User) {
            return $this->base.'/'.self::SHARED;
        }

        return $this->base.'/users/'.($user->getId() ?? throw new \LogicException('Unsaved user: no workspace.'));
    }

    /**
     * Work directory of a conversation, without creating it.
     */
    public function conversationDirectoryOf(?User $user, Uuid $conversationId): string
    {
        return $this->directoryOf($user).'/'.self::CONVERSATIONS.'/'.$conversationId->toRfc4122();
    }

    /**
     * The admins' reference documents, created on first use.
     */
    public function library(): string
    {
        return $this->ensureDirectory($this->base.'/'.self::LIBRARY);
    }

    /**
     * The library of a conversation without an account (an eval trial's), without creating it.
     */
    public function trialLibraryOf(Uuid $conversationId): string
    {
        return $this->conversationDirectoryOf(null, $conversationId).self::TRIAL_LIBRARY_SUFFIX;
    }

    /**
     * A directory of the workspace relative to its base, as the sandbox receives it.
     */
    public function relative(string $directory): string
    {
        return substr($directory, \strlen($this->base) + 1);
    }

    /**
     * Workspace root of the current user, created on first use.
     */
    public function root(): string
    {
        return $this->ensureDirectory($this->directoryOf($this->scope->user()));
    }

    /**
     * Work directory of the current conversation as the model sees it ("scratch"), created on first use
     * (null outside a conversation).
     */
    public function workDirectory(): ?string
    {
        $id = $this->scope->conversationId();
        if (!$id instanceof Uuid) {
            return null;
        }

        $this->ensureDirectory($this->conversationDirectoryOf($this->scope->user(), $id));

        return PathGuard::SCRATCH;
    }

    /**
     * Current user's directory relative to the base ("users/10", "_shared"): what the sandbox receives,
     * since it mounts the same base elsewhere.
     */
    public function relativeRoot(): string
    {
        return $this->relative($this->root());
    }

    /**
     * Confinement for a given conversation, outside any turn scope (web pages: file panel, downloads).
     * Creates the user's directory and the conversation's work directory on first use.
     */
    public function guardFor(User $owner, Uuid $conversationId): PathGuard
    {
        $root = $this->ensureDirectory($this->directoryOf($owner));
        $this->ensureDirectory($this->conversationDirectoryOf($owner, $conversationId));

        return new PathGuard($root, $conversationId->toRfc4122());
    }

    /**
     * Confinement of the current turn's scope (the worker, agent:chat, an eval trial): the user's files, or the shared
     * ones, and the current conversation's scratch/.
     */
    public function scopeGuard(): PathGuard
    {
        $id = $this->scope->conversationId();
        if ($id instanceof Uuid) {
            $this->ensureDirectory($this->conversationDirectoryOf($this->scope->user(), $id));
        }

        return new PathGuard($this->root(), $id?->toRfc4122());
    }

    /**
     * Confinement of an account alone, without a conversation (the "My files" page): no scratch/, and every
     * conversation's work directory out of reach.
     */
    public function accountGuard(User $owner): PathGuard
    {
        return new PathGuard($this->ensureDirectory($this->directoryOf($owner)), null);
    }

    private function ensureDirectory(string $dir): string
    {
        // Stateless helper: no service, Workspace is also built by hand (tests, console).
        new Filesystem()->mkdir($dir, 0o775);

        // A users/{id} (or conversations/{uuid}) link to elsewhere would take the whole session out of the sandbox.
        if (realpath($dir) !== $dir) {
            throw new \LogicException(\sprintf('"%s" must not go through a symbolic link.', $dir));
        }

        return $dir;
    }
}
