<?php

declare(strict_types=1);

namespace App\Chat;

use App\Attachment\Attachment;
use App\Attachment\PhotoReducer;
use App\Entity\Conversation;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\ModelCallRepository;
use App\Sharing\Sharing;
use App\Workspace\FileRefused;
use App\Workspace\FileScope;
use App\Workspace\PathGuard;
use App\Workspace\WorkspaceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a user message as a new turn: what NewConversation (first message) and ConversationView (the next ones)
 * share. The caller checks the budget and the attachments first, then creates or loads the conversation, then
 * calls send().
 */
final readonly class MessageSender
{
    /** Input name of the files joined to a message ("attachments[]"), outside the Symfony form. */
    public const string ATTACHMENTS = 'attachments';

    public function __construct(
        // One budget per account (limiter chat_turns, config/packages/rate_limiter.yaml), same key everywhere.
        #[Autowire(service: 'limiter.chat_turns')]
        private RateLimiterFactoryInterface $turnLimiter,
        private WorkspaceFiles $files,
        private TranslatorInterface $translator,
        private EntityManagerInterface $entityManager,
        private TurnProgress $progress,
        private MessageBusInterface $bus,
        private Sharing $sharing,
        private ModelCallRepository $calls,
        private PhotoReducer $photos,
    ) {
    }

    /**
     * Why a new turn with this model would be refused by a sharing limit (TurnFailure kind); null: it may go.
     */
    public function limitFor(User $user, string $agent): ?string
    {
        return $this->sharing->refusal($user, $agent);
    }

    /**
     * The ModelCall ids the form's "transcriptions" field carries ("12,13"; MessageType checked its shape).
     *
     * @return list<int>
     */
    public static function transcriptionIds(?string $field): array
    {
        return null === $field || '' === $field ? [] : array_map(intval(...), explode(',', $field));
    }

    /**
     * Consumes one turn of the account's budget; false when it is spent.
     */
    public function withinBudget(User $user): bool
    {
        return $this->turnLimiter->create('user-'.$user->getId())->consume()->isAccepted();
    }

    /**
     * Uploads among the request's files; the ones store() would refuse, without writing anything in the workspace.
     * A photo is turned upright, reduced and stripped of its metadata in its upload's temporary file (PhotoReducer);
     * one that cannot be is refused, never kept as sent with its GPS position.
     *
     * @param array<mixed> $uploads
     *
     * @return array{list<UploadedFile>, list<FileRefused>}
     */
    public function checkAttachments(array $uploads): array
    {
        $valid = [];
        $refused = [];
        foreach ($uploads as $upload) {
            if (!$upload instanceof UploadedFile) {
                continue;
            }
            try {
                $this->files->check($upload);
                // Read from the content (symfony/mime), never the name.
                $type = (string) $upload->getMimeType();
                if (Attachment::IMAGE === Attachment::kindOf($type) && !$this->photos->reduce($upload->getPathname(), $type)) {
                    throw new FileRefused('files.photo_not_reduced', ['name' => $upload->getClientOriginalName()]);
                }
                $valid[] = $upload;
            } catch (FileRefused $e) {
                $refused[] = $e;
            }
        }

        return [$valid, $refused];
    }

    /**
     * Stores the attachments in scratch/, names them at the end of the message ("Attached file: scratch/x.pdf",
     * in the owner's language: the model and the thread read the same lines) and queues the turn. The model
     * reads the files with its own tools: any model, no binary in the history. Photos (reduced by checkAttachments())
     * and PDFs go with the turn (AgentTurn::$attachments), which the model sees as such when it reads them
     * (App\Attachment).
     *
     * @param list<UploadedFile> $attachments    checked by checkAttachments(), which reduced their photos
     * @param list<int>          $transcriptions the questions spoken into the microphone that wrote the text
     *                                           (ModelCall ids): their cost goes to the turn, under its bubble
     * @param ChoiceAnswers|null $answers        the text answers the agent's ```choices blocks (ChoicesForm): kept
     *                                           with the question
     *
     * @throws FileRefused when storing fails after all (rare: the file was checked)
     */
    public function send(Conversation $conversation, string $text, array $attachments = [], array $transcriptions = [], ?ChoiceAnswers $answers = null): void
    {
        $attached = [];
        $shown = [];
        foreach ($attachments as $upload) {
            $kind = Attachment::kindOf((string) $upload->getMimeType());
            $path = $this->files->store(FileScope::of($conversation), $upload, PathGuard::SCRATCH);
            $attached[] = $path;
            if (null !== $kind) {
                $shown[] = $path;
            }
        }
        if ([] !== $attached) {
            $text .= "\n\n".implode("\n", array_map(fn (string $path): string => $this->translator->trans('chat.attachment', ['path' => $path]), $attached));
        }

        $turnId = Uuid::v7()->toRfc4122();
        $this->entityManager->persist($conversation);
        // Only the account's own transcriptions not sent yet: the ids come from the page.
        $owner = $conversation->getOwner()->getId();
        foreach (null === $owner ? [] : $this->calls->unsentTranscriptions($owner, $transcriptions) as $call) {
            $call->attachTo($conversation->getId(), $turnId);
        }
        $this->entityManager->flush();
        // The turn's row and its message together: the Doctrine transport writes in the same database, so a failed
        // dispatch never leaves a queued turn no worker will ever take (its conversation busy for good). The row first:
        // the worker may pick the turn up as soon as the transaction commits, and the question must already show.
        $this->entityManager->getConnection()->transactional(function () use ($conversation, $turnId, $text, $answers, $shown): void {
            $this->progress->start($conversation, $turnId, $text);
            $this->bus->dispatch(new AgentTurn($conversation->getId()->toRfc4122(), $turnId, $text, $answers?->toMetadata(), $shown));
        });
    }
}
