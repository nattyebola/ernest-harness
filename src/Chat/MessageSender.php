<?php

declare(strict_types=1);

namespace App\Chat;

use App\Attachment\Attachment;
use App\Attachment\PhotoReducer;
use App\Entity\Conversation;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\ModelCallRepository;
use App\Repository\TurnRepository;
use App\Sharing\Sharing;
use App\Workspace\FileRefused;
use App\Workspace\FileScope;
use App\Workspace\PathGuard;
use App\Workspace\WorkspaceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a user message as a new turn: what NewConversation (first message), ConversationView (the next ones) and
 * ChoicesForm (the answers to the agent's questions) share. The caller asks refusal() and checks the attachments first,
 * then creates or loads the conversation, then calls send().
 */
final readonly class MessageSender
{
    /** Input name of the files joined to a message ("attachments[]"), outside the Symfony form. */
    public const string ATTACHMENTS = 'attachments';

    /** refusal(): the conversation has a turn queued or running. */
    public const string BUSY = 'busy';

    public function __construct(
        // One budget per account (limiter chat_turns, config/packages/rate_limiter.yaml), same key everywhere.
        #[Autowire(service: 'limiter.chat_turns')]
        private RateLimiterFactoryInterface $turnLimiter,
        private WorkspaceFiles $files,
        private TranslatorInterface $translator,
        private EntityManagerInterface $entityManager,
        private TurnRepository $turns,
        private OrphanTurnReaper $reaper,
        private MessageBusInterface $bus,
        private LivePublisher $live,
        private Sharing $sharing,
        private ModelCallRepository $calls,
        private PhotoReducer $photos,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Why a message would not be sent now: "busy" (the conversation has a turn queued or running), a sharing limit (a
     * TurnFailure kind) or "rate_limited"; null: it may go, and one turn of the account's budget is used. In that
     * order, so that a refused message never uses up the budget. The message shown is chat.<refusal>.
     *
     * @param Conversation|null $conversation null for a first message
     */
    public function refusal(User $user, string $connector, ?Conversation $conversation = null): ?string
    {
        $context = ['user' => $user->getId(), 'conversation' => $conversation?->getId()->toRfc4122()];
        if ($conversation instanceof Conversation) {
            // A turn whose worker died holds the conversation no longer than its silence.
            $this->reaper->reapSilent($conversation);
            if ($this->turns->hasActiveIn($conversation)) {
                return self::BUSY;
            }
        }
        $limit = $this->sharing->refusal($user, $connector);
        if (null !== $limit) {
            $this->logger->info('Chat turn refused by a sharing limit.', ['limit' => $limit] + $context);

            return $limit;
        }
        if (!$this->turnLimiter->create('user-'.$user->getId())->consume()->isAccepted()) {
            $this->logger->info('Chat turn refused by the rate limiter.', $context);

            return 'rate_limited';
        }

        return null;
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
     * and PDFs go with the turn (Turn::getAttachments()), which the model sees as such when it reads them
     * (App\Attachment).
     *
     * All or nothing: the conversation, its turn, its transcriptions and its message are written in one transaction (the
     * Doctrine transport writes in the same database), and the files stored for a message not sent are removed.
     *
     * @param list<UploadedFile> $attachments    checked by checkAttachments(), which reduced their photos
     * @param list<int>          $transcriptions the questions spoken into the microphone that wrote the text
     *                                           (ModelCall ids): their cost goes to the turn, under its bubble
     * @param ChoiceAnswers|null $answers        the text answers the agent's ```choices blocks (ChoicesForm): kept
     *                                           with the question
     *
     * @throws FileRefused               when storing fails after all (rare: the file was checked)
     * @throws ConversationBusyException when another message was sent since refusal() (another tab, a double send)
     */
    public function send(Conversation $conversation, string $text, array $attachments = [], array $transcriptions = [], ?ChoiceAnswers $answers = null): void
    {
        $scope = FileScope::of($conversation);
        $attached = [];
        $shown = [];
        try {
            foreach ($attachments as $upload) {
                $kind = Attachment::kindOf((string) $upload->getMimeType());
                $path = $this->files->store($scope, $upload, PathGuard::SCRATCH);
                $attached[] = $path;
                if (null !== $kind) {
                    $shown[] = $path;
                }
            }
            if ([] !== $attached) {
                $text .= "\n\n".implode("\n", array_map(fn (string $path): string => $this->translator->trans('chat.attachment', ['path' => $path]), $attached));
            }
            // The connection's transaction, not wrapInTransaction(): a refusal must not close the entity manager, the
            // page is rendered after it.
            $this->entityManager->getConnection()->transactional(fn () => $this->queue($conversation, $text, $shown, $transcriptions, $answers));
        } catch (\Throwable $e) {
            $this->files->discard($scope, $attached);
            if ($e instanceof ConversationBusyException) {
                // What was flushed (its connector) is rolled back: the page must not show it.
                $this->entityManager->refresh($conversation);
            }

            throw $e;
        }
        // After the commit: the conversation's other pages (another tab, the phone) show the question and block their
        // composer, which the sender's own page does by itself.
        $this->live->refresh($conversation, LivePublisher::CONVERSATION);
    }

    /**
     * @param list<string> $shown          the photos and PDFs stored
     * @param list<int>    $transcriptions
     */
    private function queue(Conversation $conversation, string $text, array $shown, array $transcriptions, ?ChoiceAnswers $answers): void
    {
        $turnId = Uuid::v7()->toRfc4122();
        $this->entityManager->persist($conversation);
        // Only the account's own transcriptions not sent yet: the ids come from the page.
        $owner = $conversation->getOwner()->getId();
        foreach (null === $owner ? [] : $this->calls->unsentTranscriptions($owner, $transcriptions) as $call) {
            $call->attachTo($conversation->getId(), $turnId);
        }
        $this->entityManager->flush();
        if (!$this->turns->add($conversation, $turnId, $text, $answers, $shown)) {
            throw new ConversationBusyException(\sprintf('Conversation %s already has a turn queued or running.', $conversation->getId()->toRfc4122()));
        }
        $this->bus->dispatch(new AgentTurn($turnId));
    }
}
