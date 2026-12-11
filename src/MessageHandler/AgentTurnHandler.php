<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Attachment\Attachments;
use App\Chat\ChoiceAnswers;
use App\Chat\ConversationLocks;
use App\Chat\CurrentConversation;
use App\Chat\FailedTurn;
use App\Chat\LivePublisher;
use App\Chat\LiveTurnObserver;
use App\Chat\OrphanTurnReaper;
use App\Chat\TurnFailure;
use App\Chat\TurnHeartbeat;
use App\Chat\TurnMarker;
use App\Chat\TurnMetricsRecorder;
use App\Chat\TurnOutcome;
use App\Chat\TurnProgress;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnRequest;
use App\Chat\TurnRunner;
use App\Chat\TurnStatus;
use App\Chat\TurnStopped;
use App\Chat\TurnStopper;
use App\Context\ContextOverflow;
use App\Entity\Conversation;
use App\Image\BankImages;
use App\Message\AgentTurn;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Repository\ConversationRepository;
use App\Repository\TurnRepository;
use App\Sharing\LimitReached;
use App\Workspace\WorkspaceScope;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The agentic loop in the background: one turn = one Messenger message, handled by the worker. The turn itself is
 * TurnRunner's (the same in agent:chat); the handler adds the turn's row (claim, heartbeat, end), the conversation's
 * lock, availability, scope, failures and the page's signals.
 */
#[AsMessageHandler]
final readonly class AgentTurnHandler
{
    // While an earlier turn of the same conversation runs (several workers): one try for its lock per second.
    private const int LOCK_POLL_SECONDS = 1;

    /**
     * @param ServiceProviderInterface<AgentInterface> $agents
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceProviderInterface $agents,
        private ConversationRepository $conversations,
        private EntityManagerInterface $entityManager,
        private LivePublisher $live,
        private CurrentConversation $current,
        private WorkspaceScope $workspaceScope,
        private ConversationLocks $locks,
        private ModelAvailability $availability,
        private ModelCatalog $catalog,
        private MessageStoreInterface $store,
        #[Target('agent')]
        private LoggerInterface $logger,
        private TurnProgress $progress,
        private FailedTurn $failedTurn,
        private TurnRunner $runner,
        private ClockInterface $clock,
        private BankImages $bankImages,
        private Attachments $attachments,
        private TurnHeartbeat $heartbeat,
        private TurnQueuePublisher $queue,
        private TurnStopper $stopper,
        private TurnMetricsRecorder $metrics,
        private TurnRepository $turns,
        private OrphanTurnReaper $reaper,
    ) {
    }

    public function __invoke(AgentTurn $turn): void
    {
        // Taken first, in one conditional update: two workers never run the same turn, a turn stopped while queued is
        // never run, and a message Messenger hands out again after its worker died (redeliver_timeout) is skipped, its
        // turn already ended by OrphanTurnReaper. Its conversation deleted meanwhile took its row with it.
        if (!$this->progress->claim($turn->turnId)) {
            $this->logger->info('Turn skipped: no longer queued ('.$turn->turnId.').');

            return;
        }
        $this->heartbeat->start($turn->turnId);

        try {
            $this->handle($turn);
        } finally {
            $this->heartbeat->reset();
        }
    }

    private function handle(AgentTurn $turn): void
    {
        $conversation = $this->conversations->find(Uuid::fromString($turn->conversationId));
        if (!$conversation instanceof Conversation) {
            $this->logger->warning('Conversation not found: '.$turn->conversationId);

            return;
        }
        // Its bubble goes from "waiting" to "thinking…", the turns behind it move up.
        $this->queue->started($conversation, $turn->turnId);
        $state = $this->progress->state($turn->turnId);

        // Stopped by the user or by an admin turning the connector off right as this worker took
        // it: the site could not end it any more, so it is ended here, with the note the site would have written;
        // nothing is sent to the model. Before the availability check, whose note would replace it.
        $stop = $state?->stopRequested;
        if (null !== $stop) {
            $this->logger->info(\sprintf('Turn skipped: stopped before it started (%s, %s).', $stop, $turn->turnId));
            $this->stopper->endUnrun($conversation, $turn->turnId, $turn->text, $this->queuedAt($turn), $stop, [TurnStatus::Running]);
            $this->live->refresh($conversation, LivePublisher::CONVERSATION);

            return;
        }

        // The model may have been disabled (or taken away from the user) after sending: nothing is sent to it.
        // No exception: Messenger would retry a turn that cannot succeed.
        if (!$this->availability->isAvailableFor($conversation->getOwner(), $conversation->getConnector())) {
            $this->logger->warning(\sprintf('Turn skipped: model %s unavailable for %s.', $conversation->getConnector(), $conversation->getOwner()->getUserIdentifier()));
            if ($this->progress->finish($turn->turnId, TurnStatus::Failed, new TurnFailure(TurnFailure::FAILED, $turn->text))) {
                $this->metrics->recordUnrun($conversation, $turn->turnId, $this->queuedAt($turn), TurnOutcome::FAILED);
            }
            $this->live->refresh($conversation, LivePublisher::CONVERSATION);

            return;
        }

        // One turn at a time per conversation: two simultaneous turns would trample each other in the store. In the
        // order they were sent: with several workers, the one polling first got the lock, a later question could run
        // before the one it follows.
        $lock = $this->locks->of($turn->conversationId);
        $queuedAt = $this->queuedAt($turn);
        while (!$this->acquireInTurn($lock, $conversation, $turn->turnId, $queuedAt)) {
            // Not acquire(true): the turn must keep beating while it waits (OrphanTurnReaper).
            $this->heartbeat->beat();
            $this->clock->sleep(self::LOCK_POLL_SECONDS);
        }
        // From here on, each beat also refreshes the lock: before each model call and each tool, and every 30 s
        // (SIGALRM), a model call that blocks for minutes included. Not on every token: one database write per token.
        $this->heartbeat->hold($lock);
        $refresh = $this->heartbeat->beat(...);

        // Deleted while we waited for the lock: reload it from the database (not the Doctrine identity map),
        // otherwise the turn would recreate an orphaned history.
        if (0 === $this->conversations->count(['id' => $conversation->getId()])) {
            $lock->release();
            $this->logger->info('Turn skipped: conversation deleted in the meantime ('.$turn->conversationId.').');

            return;
        }
        // A turn of this conversation whose worker died: its history is closed before this turn reads it.
        $this->reaper->reapIn($conversation);
        $this->current->set($conversation, $turn->turnId);
        // Commands run in the owner's folder, with this conversation's directory as scratch/.
        $this->workspaceScope->enter($conversation->getOwner(), $conversation->getId());

        $failure = null;
        $kind = null;
        try {
            // In the owner's language (TurnRunner): prompts, injected context, summary.
            $this->run($conversation, $turn, $refresh);
            $conversation->touch();
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            // The page shows the failure at the end of the thread, with the question if the store does not hold it.
            $overflow = ContextOverflow::isCausedBy($e);
            $limit = LimitReached::in($e);
            $stopped = $e instanceof TurnStopped ? $e : null;
            $kind = $limit->kind ?? match (true) {
                $stopped instanceof TurnStopped => $stopped->kind,
                $overflow => TurnFailure::CONTEXT_FULL,
                default => TurnFailure::FAILED,
            };
            // Question stored: the history closes the turn itself, and the thread shows it as the failure note.
            $closed = $this->failedTurn->close($conversation->getId(), $this->progress->state($turn->turnId)?->storedBefore, $kind, $conversation->getOwner()->getLocale());
            $failure = $closed ? null : new TurnFailure($kind, $this->questionStored($conversation, $turn) ? null : $turn->text);
            // Context full: replaying the turn would change nothing, so explain it instead of failing the turn.
            if ($overflow) {
                $this->logger->warning('Context full, request refused by the model: '.$e->getMessage());

                return;
            }
            // Stopped by the user or by an admin turning the connector off: ended as asked.
            if ($stopped instanceof TurnStopped) {
                $this->logger->info('Turn stopped ('.$stopped->kind.').');

                return;
            }
            // A sharing limit: the turn stopped on purpose, nothing to retry nor to report as a failure.
            if ($limit instanceof LimitReached) {
                $this->logger->info('Turn stopped by a sharing limit ('.$limit->kind.').');

                return;
            }
            throw $e;
        } finally {
            // Before the page shows the answers as final, a stopped or failed turn's too: their photos are there when
            // they are drawn (never fetched by a page).
            $this->prepareImages($conversation, $turn, $refresh);
            // Done, successful or not: the turn leaves the page's active turns, the thread shows what was stored,
            // the list of conversations puts this one first. Refused when OrphanTurnReaper already ended it (this
            // worker went silent for too long): its verdict stays.
            if (!$this->progress->finish($turn->turnId, TurnStatus::endedBy($kind), $failure)) {
                $this->logger->warning('Turn {turn} had already ended (taken for an orphan): its end is not written.', ['turn' => $turn->turnId]);
            }
            $this->live->refresh($conversation, LivePublisher::CONVERSATION, LivePublisher::FILES, LivePublisher::FILE_MANAGER, LivePublisher::CONTEXT, LivePublisher::CONVERSATIONS);
            $this->current->reset();
            $this->workspaceScope->reset();
            $lock->release();
        }
    }

    /**
     * When the turn was sent (its row), for the turn_metrics of a turn that never ran.
     */
    /**
     * The conversation's lock, once no turn sent before this one is still alive; released again otherwise.
     */
    private function acquireInTurn(SharedLockInterface $lock, Conversation $conversation, string $turnId, \DateTimeImmutable $queuedAt): bool
    {
        if (!$lock->acquire()) {
            return false;
        }
        $aliveSince = $this->clock->now()->modify(\sprintf('-%d seconds', (int) TurnHeartbeat::SILENCE));
        if ($this->turns->hasLiveTurnBefore($conversation->getId(), $turnId, $queuedAt, $aliveSince)) {
            $lock->release();

            return false;
        }

        return true;
    }

    private function queuedAt(AgentTurn $turn): \DateTimeImmutable
    {
        return $this->turns->get($turn->turnId)?->getQueuedAt() ?? $this->clock->now();
    }

    /**
     * @param \Closure(): void $refresh beats for the turn (TurnHeartbeat), which refreshes its conversation's lock
     */
    private function run(Conversation $conversation, AgentTurn $turn, \Closure $refresh): void
    {
        $owner = $conversation->getOwner();
        $id = $conversation->getId();
        $storedBefore = \count($this->store->load($id));
        $this->progress->begin($turn->turnId, $storedBefore);
        $this->live->refresh($conversation, LivePublisher::turn($turn->turnId));

        // The question carries its turn id: on reload, the decisions on its tool calls are looked for in this turn only.
        // Answers to the agent's choices go with it: the questions show them ticked (ChoicesForm); so do its photos and
        // PDFs, described now (in the conversation's jail for a PDF's pages: WorkspaceScope is set).
        $question = TurnMarker::question($turn->text, $turn->turnId, ChoiceAnswers::fromMetadata($turn->answers), $this->attachments->describe($turn->attachments));
        $this->runner->run(
            $this->agents->get($this->catalog->agentOf($conversation->getConnector())),
            new TurnRequest($conversation->getConnector(), $id, $question, $storedBefore, $owner->getLocale(), $owner->getTimezone()),
            new LiveTurnObserver($conversation, $turn->turnId, $this->progress, $this->live, $refresh, $this->clock),
        );
    }

    /**
     * The photos the turn's answers show (```image blocks naming a subject), fetched from Wikimedia in the owner's
     * language (docs/rendering.md); those Wikimedia did not give are queued for later (BankImagesRequested).
     * Never throws: the turn's answer is stored whatever happens here.
     *
     * @param \Closure(): void $refresh refreshes the turn's locks
     */
    private function prepareImages(Conversation $conversation, AgentTurn $turn, \Closure $refresh): void
    {
        $storedBefore = $this->progress->state($turn->turnId)?->storedBefore;
        if (null === $storedBefore) {
            // The turn ended before the agent stored anything.
            return;
        }
        try {
            $texts = [];
            foreach (\array_slice($this->store->load($conversation->getId())->getMessages(), $storedBefore) as $message) {
                $text = $message instanceof AssistantMessage ? $message->asText() : null;
                if (null !== $text && '' !== trim($text)) {
                    $texts[] = $text;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Photos not looked up: '.$e->getMessage());

            return;
        }
        if ([] !== $texts) {
            $this->bankImages->prepare($texts, $conversation->getOwner()->getLocale(), $conversation->getId(), $refresh);
        }
    }

    /**
     * True once the agent saved the turn's question (it does so right before the first model call).
     */
    private function questionStored(Conversation $conversation, AgentTurn $turn): bool
    {
        $storedBefore = $this->progress->state($turn->turnId)?->storedBefore;

        return null !== $storedBefore && \count($this->store->load($conversation->getId())) > $storedBefore;
    }
}
