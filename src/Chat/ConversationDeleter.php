<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Tool\SandboxSessions;
use App\Voice\TurnSpeech;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Deletes conversations: the record (conversation table), the history (ai_conversations table),
 * the agent's work directory (workspace/users/{id}/conversations/{uuid}/) and its answers read aloud (TurnSpeech).
 *
 * The two tables are not linked by a foreign key (the store is managed by symfony/ai):
 * a database-side cascade delete would leave the messages orphaned, hence this service.
 */
final readonly class ConversationDeleter
{
    public function __construct(
        private ConversationLocks $locks,
        private ConversationRepository $conversations,
        private EntityManagerInterface $entityManager,
        private MessageStoreInterface $store,
        private Workspace $workspace,
        private Filesystem $filesystem,
        private SandboxSessions $sessions,
        private TurnSpeech $speech,
    ) {
    }

    /**
     * @throws ConversationBusyException if a turn is running
     */
    public function delete(Conversation $conversation): void
    {
        $this->deleteAll([$conversation]);
    }

    /**
     * All conversations of an account. Flushing is left to the caller, which also deletes the account
     * (and its whole directory, work directories included).
     *
     * @return list<SharedLockInterface> locks the caller must release after its flush
     *
     * @throws ConversationBusyException if a turn is running in any of them (nothing is deleted)
     */
    public function removeAllOf(User $owner): array
    {
        return $this->remove($this->conversations->findBy(['owner' => $owner]));
    }

    /**
     * @param list<Conversation> $conversations
     */
    private function deleteAll(array $conversations): void
    {
        $directories = [
            ...array_map(fn (Conversation $c): string => $this->workspace->conversationDirectoryOf($c->getOwner(), $c->getId()), $conversations),
            ...array_map($this->speech->conversationDirectory(...), $conversations),
        ];
        $locks = $this->remove($conversations);
        try {
            $this->entityManager->flush();
            // After the flush and under lock: if the database refuses, the files stay; no turn can write to them.
            // Filesystem::remove deletes symlinks without following their target.
            $this->filesystem->remove($directories);
        } finally {
            array_walk($locks, static fn (SharedLockInterface $lock) => $lock->release());
        }
    }

    /**
     * All or nothing: take every lock first, without waiting, then delete.
     *
     * @param list<Conversation> $conversations
     *
     * @return list<SharedLockInterface>
     */
    private function remove(array $conversations): array
    {
        $locks = [];
        foreach ($conversations as $conversation) {
            $lock = $this->locks->of($conversation->getId());
            if (!$lock->acquire()) {
                array_walk($locks, static fn (SharedLockInterface $held) => $held->release());

                throw new ConversationBusyException(\sprintf('A turn is running in conversation %s.', $conversation->getId()->toRfc4122()));
            }
            $locks[] = $lock;
        }

        foreach ($conversations as $conversation) {
            $this->store->delete($conversation->getId());
            $this->entityManager->remove($conversation);
            // Its shell in the sandbox, which would otherwise live 10 more minutes.
            $this->sessions->stop($conversation->getId());
        }

        return $locks;
    }
}
