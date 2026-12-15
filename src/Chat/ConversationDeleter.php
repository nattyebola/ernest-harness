<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Repository\TurnRepository;
use App\Tool\SandboxSessions;
use App\Voice\TurnSpeech;
use App\Workspace\Workspace;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Component\Filesystem\Filesystem;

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
        private ConversationRepository $conversations,
        private TurnRepository $turns,
        private OrphanTurnReaper $reaper,
        private EntityManagerInterface $entityManager,
        private MessageStoreInterface $store,
        private Workspace $workspace,
        private Filesystem $filesystem,
        private SandboxSessions $sessions,
        private TurnSpeech $speech,
        private TurnQueuePublisher $queue,
    ) {
    }

    /**
     * @throws ConversationBusyException if a turn is running
     */
    public function delete(Conversation $conversation): void
    {
        $this->remove([$conversation], $conversation, [
            $this->workspace->conversationDirectoryOf($conversation->getOwner(), $conversation->getId()),
            $this->speech->conversationDirectory($conversation),
        ]);
    }

    /**
     * An account with all its conversations, its whole directory (work directories included) and its answers read aloud.
     *
     * @throws ConversationBusyException if a turn is running in any of them (nothing is deleted)
     */
    public function deleteAccount(User $account): void
    {
        $this->remove($this->conversations->findBy(['owner' => $account]), $account, [
            $this->workspace->directoryOf($account),
            $this->speech->accountDirectory($account),
        ]);
    }

    /**
     * All or nothing, in one transaction. A queued turn goes with its conversation; a running one refuses the deletion.
     * Both rows are locked until the commit: the conversation's, so that no message is added to it, then its turn's, so
     * that no worker takes it meanwhile (its claim waits, then finds the turn gone).
     *
     * @param list<Conversation> $conversations
     * @param object             $entity        the conversation or account to remove, its conversations with it
     * @param list<string>       $directories   computed before: Doctrine resets an account's id to null after the flush
     */
    private function remove(array $conversations, object $entity, array $directories): void
    {
        // A turn whose worker died does not hold a conversation up.
        array_walk($conversations, fn (Conversation $conversation): int => $this->reaper->reapSilent($conversation));

        $queued = $this->entityManager->getConnection()->transactional(function () use ($conversations, $entity): bool {
            $queued = false;
            foreach ($conversations as $conversation) {
                $this->entityManager->lock($conversation, LockMode::PESSIMISTIC_WRITE);
                $status = $this->turns->lockActive($conversation->getId())?->getStatus();
                if (TurnStatus::Running === $status) {
                    throw new ConversationBusyException(\sprintf('A turn is running in conversation %s.', $conversation->getId()->toRfc4122()));
                }
                $queued = $queued || TurnStatus::Queued === $status;
            }
            // Histories are not linked to the conversations by a foreign key: deleted explicitly.
            foreach ($conversations as $conversation) {
                $this->store->delete($conversation->getId());
                $this->entityManager->remove($conversation);
            }
            $this->entityManager->remove($entity);
            $this->entityManager->flush();

            return $queued;
        });

        if ($queued) {
            // The turns that waited behind it move up.
            $this->queue->waiting();
        }
        foreach ($conversations as $conversation) {
            // Its shell in the sandbox, before the files: a job it left in the background would write new ones while they
            // are removed, and make the removal fail.
            $this->sessions->stop($conversation->getId());
        }
        // After the commit: if the database refuses, the files stay. Last, as it may throw.
        // Filesystem::remove deletes symlinks without following their target.
        $this->filesystem->remove($directories);
    }
}
