<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\ConversationBusyException;
use App\Chat\MessageSender;
use App\Chat\OpenChoices;
use App\Chat\TranscriptBuilder;
use App\Chat\TranscriptEntry;
use App\Chat\TurnFailure;
use App\Chat\TurnProgress;
use App\Chat\TurnState;
use App\Chat\TurnStopper;
use App\Entity\Conversation;
use App\Form\MessageType;
use App\Markdown\Block\Choices;
use App\Markdown\Block\ChoicesBlock;
use App\Markdown\TextSegments;
use App\Model\ModelAvailability;
use App\Repository\ModelCallRepository;
use App\Security\ConversationAccess;
use App\Voice\AccountSpeech;
use App\Voice\AccountTranscription;
use App\Voice\SpeechAutoplay;
use App\Voice\TranscriptionAction;
use App\Workspace\FileRefused;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The conversation page's main column: model header, stored thread, active turn (a Turn child), message form.
 *
 * Usage: <twig:ConversationView id="conversation" :conversationId="conversation.id.toRfc4122" />
 * Re-rendered after a send (its own action, and a signal for the conversation's other pages) and when the worker signals
 * the end of a turn or a compaction (live_render on #conversation). Between the two, only the Turn child re-renders: Live Components skip
 * a child whose props did not change.
 */
#[AsLiveComponent]
final class ConversationView extends AbstractController
{
    use ComponentToolsTrait;
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    /** Emitted by a ChoicesForm once its answers are sent: the view shows the new turn. */
    public const string ANSWERED = 'choices:answered';

    #[LiveProp]
    public string $conversationId = '';

    /**
     * Incremented by each send: the text area gets a new id, so the re-render replaces it (emptied). Live
     * keeps the value of the focused field otherwise, and Ctrl+Enter leaves the focus in it.
     */
    #[LiveProp]
    public int $sent = 0;

    /**
     * Incremented each time a ChoicesForm sends its answers, and given to the open one ($round): its turn may end before
     * this view renders it closed, and Live skips a child whose props did not change, which would then stay frozen.
     */
    #[LiveProp]
    public int $answers = 0;

    /** Why the last send sent nothing (MessageSender::refusal(), this render only): chat.<refusal> is shown. */
    public ?string $refusal = null;

    /** @var list<FileRefused> Attachments refused by the last send, which then sent nothing (this render only). */
    public array $refused = [];

    private ?Conversation $conversation = null;

    /** Read once per render, like the entries: null is an answer too (no turn), hence the flag. */
    private ?TurnState $active = null;

    private bool $activeRead = false;

    /** @var list<TranscriptEntry>|null */
    private ?array $entries = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly TranscriptBuilder $transcript,
        private readonly TurnProgress $progress,
        private readonly ModelAvailability $availability,
        private readonly MessageSender $sender,
        private readonly LoggerInterface $logger,
        private readonly ModelCallRepository $modelCalls,
        private readonly TurnStopper $stopper,
        private readonly AccountSpeech $speech,
        private readonly AccountTranscription $transcription,
        private readonly OpenChoices $openChoices,
        private readonly TextSegments $segments,
    ) {
    }

    /**
     * How the owner hears answers (chat/_listen.html.twig): null without the 🔊 (no right to paid models, speech
     * connector off); else which turns, ending on this page, are read without a click: every one, none, or those
     * whose question was spoken into the microphone (a transcription brought its cost to the turn).
     *
     * The version (AccountSpeech::version()) goes into the 🔊 URLs, so that the browser's copy of a chunk is not played
     * after the owner chose another voice or language.
     *
     * @return array{autoplay: list<string>|bool, version: string}|null true: every turn; false: none; a list: these turn ids
     */
    public function getListen(): ?array
    {
        $conversation = $this->conversation();
        $owner = $conversation->getOwner();
        if (!$this->speech->allows($owner)) {
            return null;
        }

        return [
            'autoplay' => match ($owner->getSpeechAutoplay()) {
                SpeechAutoplay::Always => true,
                SpeechAutoplay::Never => false,
                SpeechAutoplay::Microphone => array_keys(array_filter($this->modelCalls->voiceOf($conversation->getId()), static fn (array $turn): bool => $turn['spoken'])),
            },
            'version' => $this->speech->version($owner),
        ];
    }

    /**
     * The composer's microphone (chat/_microphone.html.twig): null without it (no right to paid models, transcription
     * connector off); else whether the transcribed question is sent right away.
     *
     * @return array{send: bool, conversation: string}|null
     */
    public function getMicrophone(): ?array
    {
        $conversation = $this->conversation();
        $owner = $conversation->getOwner();

        return $this->transcription->allows($owner)
            ? ['send' => TranscriptionAction::Send === $owner->getTranscriptionAction(), 'conversation' => $conversation->getId()->toRfc4122()]
            : null;
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    /**
     * Sends the message, with its attachments if any (MessageSender). Refused (a turn still runs, a limit, an
     * attachment), it sends nothing: the text stays in the form, the chosen files too (attachments_controller.js).
     */
    #[LiveAction]
    public function send(Request $request): void
    {
        // Invalid (empty text, model withdrawn meanwhile): re-rendered with the errors.
        $this->submitForm();

        $conversation = $this->conversation();
        /** @var array{text: string, connector?: string, transcriptions?: ?string} $data */
        $data = $this->getForm()->getData();
        $this->refusal = $this->sender->refusal($conversation->getOwner(), $data['connector'] ?? $conversation->getConnector(), $conversation);
        if (null !== $this->refusal) {
            return;
        }

        [$attachments, $this->refused] = $this->sender->checkAttachments($request->files->all(MessageSender::ATTACHMENTS));
        if ([] !== $this->refused) {
            return;
        }

        if (isset($data['connector']) && $data['connector'] !== $conversation->getConnector()) {
            $conversation->changeConnector($data['connector']);
        }
        try {
            $this->sender->send($conversation, $data['text'], $attachments, MessageSender::transcriptionIds($data['transcriptions'] ?? null));
        } catch (FileRefused $refused) {
            $this->refused[] = $refused;

            return;
        } catch (ConversationBusyException) {
            $this->refusal = MessageSender::BUSY;

            return;
        }
        if ([] !== $attachments) {
            // The header's "Files" counts them right away (FilesButton listens to this event).
            $this->emit(FilesButton::CHANGED);
        }

        $this->resetForm();
        // resetForm() keeps the "validated" flag set by submitForm(): the next render (the worker's end-of-turn
        // signal) would validate the emptied text area and flag it as blank.
        $this->isValidated = false;
        $this->validatedFields = [];
        ++$this->sent;
        $this->stale();
    }

    /**
     * The composer is validated when sent (send()), never field by field. Live marks a field as validated on any
     * change event, and the browser fires one when the text area sent with Ctrl+Enter loses the focus to the new one,
     * after the send: the next re-render (the worker's end-of-turn signal) flagged the emptied field as blank. Runs
     * before ComponentWithFormTrait::submitFormOnRender() (priority 0).
     */
    #[PreReRender(priority: 10)]
    public function validateOnlyWhenSent(): void
    {
        if (!$this->isValidated) {
            $this->validatedFields = [];
        }
    }

    /**
     * A ChoicesForm sent its answers (a new turn): re-rendered with it, which also freezes the form.
     */
    #[LiveListener(self::ANSWERED)]
    public function answered(): void
    {
        ++$this->answers;
        $this->stale();
    }

    /**
     * Id of the agent message whose ```choices still wait for an answer (OpenChoices), given to its ChoicesForm.
     */
    public function getOpenChoices(): ?string
    {
        return !$this->getActive() instanceof TurnState && $this->isAvailable() ? $this->openChoices->inThread($this->getEntries()) : null;
    }

    /**
     * How many questions (```choices) the conversation asked before each answer that asks some: the colors of their
     * bands alternate over the whole thread (ChoicesForm::getGroups()).
     *
     * @return array<string, int> by message id
     */
    public function getQuestionsBefore(): array
    {
        $before = [];
        $asked = 0;
        foreach ($this->getEntries() as $entry) {
            foreach ($entry->parts as $part) {
                if (TranscriptEntry::ASSISTANT !== $part->kind || null === $part->messageId) {
                    continue;
                }
                // Read from their code alone: questions() would draw the answer's maps too.
                $questions = array_filter($this->segments->codesOf($part->text, ChoicesBlock::LANGUAGE), static fn (string $code): bool => Choices::parse($code) instanceof Choices);
                if ([] !== $questions) {
                    $before[$part->messageId] = $asked;
                    $asked += \count($questions);
                }
            }
        }

        return $before;
    }

    /**
     * The composer's Stop button, or Escape: stops the conversation's turn, running or queued (TurnStopper); the
     * composer says so until a running one ends (isStopping()).
     */
    #[LiveAction]
    public function stop(): void
    {
        $this->stopper->stop($this->conversation());
        $this->logger->info('Turn stopped by the user.', ['conversation' => $this->conversationId]);
        $this->stale();
    }

    /**
     * A running turn the user asked to stop, not ended yet (a command finishes first, 30 s at most).
     */
    public function isStopping(): bool
    {
        $turn = $this->getActive();

        return true === $turn?->started() && null !== $turn->stopRequested;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation();
    }

    /**
     * Stored messages before the running turn: its own are shown by its Turn.
     *
     * @return list<TranscriptEntry>
     */
    public function getEntries(): array
    {
        return $this->entries ??= $this->transcript->fold($this->transcript->build($this->conversation(), until: $this->getActive()?->storedBefore));
    }

    public function getActive(): ?TurnState
    {
        if (!$this->activeRead) {
            $this->active = $this->progress->active($this->conversation()->getId());
            $this->activeRead = true;
        }

        return $this->active;
    }

    public function getFailure(): ?TurnFailure
    {
        return $this->progress->lastFailure($this->conversation()->getId());
    }

    public function isAvailable(): bool
    {
        $conversation = $this->conversation();

        return $this->availability->isAvailableFor($conversation->getOwner(), $conversation->getConnector());
    }

    /**
     * @return FormInterface<array{text: string, connector?: string, transcriptions?: ?string}|null>
     */
    protected function instantiateForm(): FormInterface
    {
        // Model still available: plain text area. Otherwise, choosing a replacement is required.
        $conversation = $this->conversation();
        $unavailable = !$this->isAvailable();

        return $this->createForm(MessageType::class, null, [
            'with_connector' => $unavailable,
            'models' => $unavailable ? $this->availability->availableFor($conversation->getOwner()) : [],
            // Submitted through a LiveAction, which Live Components protect themselves (POST with a custom
            // Accept header: a cross-site page cannot send it without a CORS preflight).
            'csrf_protection' => false,
        ]);
    }

    /**
     * Fields are sent with the action only: no re-render on each change of the text area.
     */
    private function getDataModelValue(): string
    {
        return 'norender|*';
    }

    /**
     * The conversation changed during this request: its turn and entries are read again.
     */
    private function stale(): void
    {
        $this->active = null;
        $this->activeRead = false;
        $this->entries = null;
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
