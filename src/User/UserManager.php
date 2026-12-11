<?php

declare(strict_types=1);

namespace App\User;

use App\Chat\ConversationBusyException;
use App\Chat\ConversationDeleter;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Voice\TurnSpeech;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Single entry point to create, update and delete accounts (console, web admin, API).
 */
final readonly class UserManager
{
    public const int MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $hasher,
        private UserRepository $users,
        private ConversationDeleter $conversations,
        private Workspace $workspace,
        private Filesystem $filesystem,
        private TurnSpeech $speech,
        private LockFactory $locks,
    ) {
    }

    public function changePassword(User $user, #[\SensitiveParameter] string $plainPassword): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
    }

    /**
     * @throws LastAdministratorException the account loses the administrator role and no other administrator is left
     */
    public function save(User $user): void
    {
        $id = $user->getId();
        if (null === $id || $user->isAdmin()) {
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            return;
        }

        // The form checked the count already, but another administrator may lose the role (or be deleted) between
        // that check and this write: counted again, and written, under the lock every such change takes.
        $this->underAdminsLock(function () use ($user, $id): void {
            if ($this->users->isStoredAdmin($id) && $this->users->countAdmins() <= 1) {
                throw new LastAdministratorException();
            }
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        });
    }

    /**
     * Deletes the account, its conversations (records and histories), its rights (model_access column)
     * its workspace directory and its answers read aloud.
     *
     * @param User|null $actor the account requesting the deletion (null: API back office, technical account)
     *
     * @throws UserDeletionRefusedException oneself, or last administrator
     * @throws ConversationBusyException    a turn is still running in one of its conversations (nothing is deleted)
     */
    public function delete(User $user, ?User $actor = null): void
    {
        if ($actor?->getId() === $user->getId()) {
            throw new UserDeletionRefusedException(UserDeletionRefusedException::SELF);
        }

        $this->underAdminsLock(function () use ($user): void {
            if ($user->isAdmin() && $this->users->countAdmins() <= 1) {
                throw new UserDeletionRefusedException(UserDeletionRefusedException::LAST_ADMIN);
            }

            // Histories are not linked to the account by a foreign key: delete them explicitly.
            $locks = $this->conversations->removeAllOf($user);
            // Computed before the deletion: Doctrine resets the id to null after the flush.
            $directories = [$this->workspace->directoryOf($user), $this->speech->accountDirectory($user)];
            try {
                $this->entityManager->remove($user);
                $this->entityManager->flush();
                // After the flush: if the database refuses, the files stay. Filesystem::remove does not follow links.
                $this->filesystem->remove($directories);
            } finally {
                array_walk($locks, static fn (SharedLockInterface $lock) => $lock->release());
            }
        });
    }

    /**
     * Runs a change that may remove an administrator, one at a time across processes: two administrators who remove
     * each other's role (or delete each other) at the same moment would otherwise both count two and leave none.
     *
     * @param \Closure(): void $change
     */
    private function underAdminsLock(\Closure $change): void
    {
        $lock = $this->locks->createLock('users-admins', ttl: 30.0);
        $lock->acquire(true);
        try {
            $change();
        } finally {
            $lock->release();
        }
    }
}
