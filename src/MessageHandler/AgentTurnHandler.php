<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Attachment\Attachments;
use App\Chat\CurrentConversation;
use App\Chat\LivePublisher;
use App\Chat\LiveTurnObserver;
use App\Chat\TurnCloser;
use App\Chat\TurnFailure;
use App\Chat\TurnHeartbeat;
use App\Chat\TurnMarker;
use App\Chat\TurnProgress;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnRequest;
use App\Chat\TurnRunner;
use App\Chat\TurnStopped;
use App\Entity\Turn;
use App\Image\BankImages;
use App\Message\AgentTurn;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Repository\TurnRepository;
use App\Workspace\WorkspaceScope;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The agentic loop in the background: one turn = one Messenger message, handled by the worker. The turn itself is
 * TurnRunner's (the same in agent:chat); the handler adds the turn's row (claim, heartbeat, end), availability, scope,
 * failures and the page's signals. A conversation has one active turn at most (index turn_one_active): nothing else
 * writes its history meanwhile.
 */
#[AsMessageHandler]
final readonly class AgentTurnHandler
{
    /**
     * @param ServiceProviderInterface<AgentInterface> $agents
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceProviderInterface $agents,
        private EntityManagerInterface $entityManager,
        private LivePublisher $live,
        private CurrentConversation $current,
        private WorkspaceScope $workspaceScope,
        private ModelAvailability $availability,
        private ModelCatalog $catalog,
        private MessageStoreInterface $store,
        #[Target('agent')]
        private LoggerInterface $logger,
        private TurnProgress $progress,
        private TurnRepository $turns,
        private TurnCloser $closer,
        private TurnRunner $runner,
        private ClockInterface $clock,
        private BankImages $bankImages,
        private Attachments $attachments,
        private TurnHeartbeat $heartbeat,
        private TurnQueuePublisher $queue,
    ) {
    }

    public function __invoke(AgentTurn $message): void
    {
        // Taken first, in one conditional update: two workers never run the same turn, a turn stopped while queued is
        // never run, and a message Messenger hands out again after its worker died (redeliver_timeout) is skipped, its
        // turn already ended by OrphanTurnReaper. Its conversation deleted meanwhile took its row with it.
        $turn = $this->turns->claim($message->turnId) ? $this->turns->get($message->turnId) : null;
        if (!$turn instanceof Turn) {
            $this->logger->info('Turn skipped: no longer queued ('.$message->turnId.').');

            return;
        }
        $this->heartbeat->start($turn->getId());

        try {
            $this->handle($turn);
        } finally {
            $this->heartbeat->reset();
        }
    }

    private function handle(Turn $turn): void
    {
        $conversation = $turn->getConversation();
        // Its bubble goes from "waiting" to "thinking…", the turns behind it move up.
        $this->queue->started($conversation, $turn->getId());

        // Not run, nothing sent to the model: a stop asked right as this worker took the turn (the site could not end
        // it any more), or its model disabled, or taken away from the user, after sending. The stop first: it is what
        // the note must say.
        $refusal = $turn->getStopRequested();
        if (null === $refusal && !$this->availability->isAvailableFor($conversation->getOwner(), $conversation->getConnector())) {
            $refusal = TurnFailure::FAILED;
            $this->logger->warning(\sprintf('Model %s unavailable for %s.', $conversation->getConnector(), $conversation->getOwner()->getUserIdentifier()));
        }
        if (null !== $refusal) {
            $this->logger->info(\sprintf('Turn ended before it started (%s, %s).', $refusal, $turn->getId()));
            $this->closer->endUnrun($turn, $refusal);

            return;
        }

        $this->current->set($conversation, $turn->getId());
        // Commands run in the owner's folder, with this conversation's directory as scratch/.
        $this->workspaceScope->enter($conversation->getOwner(), $conversation->getId());

        $failure = null;
        try {
            // In the owner's language (TurnRunner): prompts, injected context, summary.
            $this->run($turn);
            $conversation->touch();
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $failure = TurnFailure::kindOf($e);
            // A real failure goes to Messenger's "failed" transport (never retried). The others end the turn on
            // purpose (stopped, a sharing limit) or would fail the same way again (context full).
            if (TurnFailure::FAILED === $failure && !$e instanceof TurnStopped) {
                throw $e;
            }
            $this->logger->log(TurnFailure::CONTEXT_FULL === $failure ? LogLevel::WARNING : LogLevel::INFO, 'Turn ended without its answer ({kind}): {reason}', ['kind' => $failure, 'reason' => $e->getMessage()]);
        } finally {
            // Before the page shows the answers as final, a stopped or failed turn's too: their photos are there when
            // they are drawn (never fetched by a page).
            $this->prepareImages($turn);
            // Done, successful or not: the thread shows what was stored and, on a failure, the note that closes the
            // history; the list of conversations puts this one first. Refused when OrphanTurnReaper already ended the
            // turn (this worker went silent for too long): its verdict stays, and the history may be the next turn's.
            if (!$this->closer->close($turn->getId(), $failure)) {
                $this->logger->warning('Turn {turn} had already ended (taken for an orphan): its end is not written.', ['turn' => $turn->getId()]);
            }
            $this->live->refresh($conversation, LivePublisher::CONVERSATION, LivePublisher::FILES, LivePublisher::FILE_MANAGER, LivePublisher::CONTEXT, LivePublisher::CONVERSATIONS);
            $this->current->reset();
            $this->workspaceScope->reset();
        }
    }

    private function run(Turn $turn): void
    {
        $conversation = $turn->getConversation();
        $owner = $conversation->getOwner();
        $id = $conversation->getId();
        $storedBefore = \count($this->store->load($id));
        $this->turns->begin($turn->getId(), $storedBefore);
        $this->live->refresh($conversation, LivePublisher::turn($turn->getId()));

        // The question carries its turn id: on reload, the decisions on its tool calls are looked for in this turn only.
        // Answers to the agent's choices go with it: the questions show them ticked (ChoicesForm); so do its photos and
        // PDFs, described now (in the conversation's jail for a PDF's pages: WorkspaceScope is set).
        $question = TurnMarker::question($turn->getQuestion(), $turn->getId(), $turn->getAnswers(), $this->attachments->describe($turn->getAttachments()));
        $this->runner->run(
            $this->agents->get($this->catalog->agentOf($conversation->getConnector())),
            new TurnRequest($conversation->getConnector(), $id, $question, $storedBefore, $owner->getLocale(), $owner->getTimezone()),
            // Beats before each model call and each tool, besides the SIGALRM every 30 s. Not on every token: one
            // database write per token.
            new LiveTurnObserver($conversation, $turn->getId(), $this->progress, $this->turns, $this->live, $this->heartbeat->beat(...), $this->clock),
        );
    }

    /**
     * The photos the turn's answers show (```image blocks naming a subject), fetched from Wikimedia in the owner's
     * language (docs/rendering.md); those Wikimedia did not give are queued for later (BankImagesRequested).
     * Never throws: the turn's answer is stored whatever happens here.
     */
    private function prepareImages(Turn $turn): void
    {
        $conversation = $turn->getConversation();
        $storedBefore = $this->progress->state($turn->getId())?->storedBefore;
        if (null === $storedBefore) {
            // The turn ended before the agent stored anything, or without this worker (OrphanTurnReaper).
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
            $this->bankImages->prepare($texts, $conversation->getOwner()->getLocale(), $conversation->getId(), $this->heartbeat->beat(...));
        }
    }
}
