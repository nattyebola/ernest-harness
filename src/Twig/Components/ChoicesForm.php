<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\ChoiceAnswers;
use App\Chat\MessageSender;
use App\Chat\OpenChoices;
use App\Entity\Conversation;
use App\Entity\User;
use App\Markdown\Block\Choices;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use App\Security\ConversationAccess;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * A final answer of the agent that asks something with ```choices blocks: its text, each block as a group of radio
 * buttons or check boxes (a lone one-answer question: one button per answer, as in Claude Code), and a field where the
 * agent offers a free answer. The answers go as the next message (ChoiceAnswers::text()), a new turn: the agent's turn
 * ended on its question.
 *
 * Usage (chat/_part.html.twig, in ConversationView only): component('ChoicesForm', {id, conversationId, messageId,
 * text, open}). `open` comes from the parent (OpenChoices): the questions of the thread's last bubble, no turn
 * running. Answered or passed over, the form is frozen: what was answered stays ticked (kept with the message sent,
 * ChoiceAnswers::METADATA_KEY).
 *
 * The text between the blocks is never re-rendered by this component (data-live-ignore): formulas and diagrams drawn
 * by their controllers stay drawn when the form changes.
 */
#[AsLiveComponent]
final class ChoicesForm extends AbstractController
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public string $conversationId = '';

    /** The stored agent message holding the questions. */
    #[LiveProp]
    public string $messageId = '';

    /** Its text (signed by Live, like every prop the browser cannot write). */
    #[LiveProp]
    public string $text = '';

    /** Whether the questions still wait for an answer: the parent says so at each of its renders. */
    #[LiveProp(updateFromParent: true)]
    public bool $open = false;

    /**
     * What is ticked, by question number: an option's index for radio buttons, a list of them for check boxes.
     *
     * @var array<mixed>
     */
    #[LiveProp(writable: true)]
    public array $chosen = [];

    /**
     * The free answers, by question number.
     *
     * @var array<mixed>
     */
    #[LiveProp(writable: true)]
    public array $others = [];

    /** The answers left this page: frozen until the worker stores them with the message. */
    #[LiveProp]
    public bool $sent = false;

    /** Why the last send sent nothing: a translation key (this render only). */
    public ?string $error = null;

    /** @var list<TextSegment>|null */
    private ?array $segments = null;

    private ?Conversation $conversation = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly TextSegments $textSegments,
        private readonly OpenChoices $openChoices,
        private readonly MessageSender $sender,
        private readonly MessageStoreInterface $store,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Check boxes need a list to add to (Live ticks a box into an array model), radio buttons an empty value.
     */
    #[PostMount]
    public function prepare(): void
    {
        foreach ($this->getQuestions() as $question) {
            $this->chosen[$question->number] = $question->block instanceof Choices && $question->block->multiple ? [] : '';
            $this->others[$question->number] = '';
        }
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    /**
     * @return list<TextSegment>
     */
    public function getSegments(): array
    {
        return $this->segments ??= $this->textSegments->of($this->text);
    }

    /**
     * @return list<TextSegment>
     */
    public function getQuestions(): array
    {
        return array_values(array_filter($this->getSegments(), static fn (TextSegment $segment): bool => $segment->isQuestion()));
    }

    /** One question with one answer and no free answer: a button per answer, a click sends it. */
    public function isLone(): bool
    {
        $questions = $this->getQuestions();

        return 1 === \count($questions) && $questions[0]->block instanceof Choices && $questions[0]->block->isSingle();
    }

    /**
     * What was answered: kept with the message that answered (the latest, if the questions were answered twice: a
     * failed turn leaves them open), else what this page just sent; null if not answered.
     */
    public function getGiven(): ?ChoiceAnswers
    {
        $given = null;
        foreach ($this->store->load($this->conversation()->getId())->getMessages() as $message) {
            $answers = ChoiceAnswers::of($message);
            if ($answers instanceof ChoiceAnswers && $answers->asked === $this->messageId) {
                $given = $answers;
            }
        }

        return $given ?? ($this->sent ? $this->submitted() : null);
    }

    public function isAnswerable(): bool
    {
        return $this->open && !$this->sent;
    }

    /**
     * "Send my answers": every question at once.
     */
    #[LiveAction]
    public function answer(): void
    {
        $this->send($this->submitted());
    }

    /**
     * A lone question's button: its answer, sent at once.
     */
    #[LiveAction]
    public function choose(#[LiveArg] int $option): void
    {
        $this->chosen = [0 => (string) $option];
        $this->send($this->submitted());
    }

    private function send(ChoiceAnswers $answers): void
    {
        if ($this->sent) {
            return;
        }
        $conversation = $this->conversation();
        // Checked again here: the page may be older than the last turn (another tab, a message typed meanwhile).
        if ($this->openChoices->of($conversation) !== $this->messageId) {
            $this->open = false;
            $this->error = 'chat.choices.closed';

            return;
        }
        if ($answers->isEmpty()) {
            $this->error = 'chat.choices.empty';

            return;
        }

        $user = $this->getUser();
        // The composer's checks (ConversationView::send()): sharing limits first, so that a refused turn does not use
        // up the account's budget of turns.
        $limit = $user instanceof User ? $this->sender->limitFor($user, $conversation->getConnector()) : null;
        if (null !== $limit) {
            $this->logger->info('Choice answers refused by a sharing limit.', ['conversation' => $this->conversationId, 'limit' => $limit]);
            $this->error = 'chat.'.$limit;

            return;
        }
        if (!$user instanceof User || !$this->sender->withinBudget($user)) {
            $this->logger->info('Choice answers refused by the rate limiter.', ['conversation' => $this->conversationId]);
            $this->error = 'chat.rate_limited';

            return;
        }

        $this->sender->send($conversation, $answers->text($this->getQuestions(), $this->translator), answers: $answers);
        $this->sent = true;
        // The conversation shows the new turn (and gives this form open: false).
        $this->emitUp(ConversationView::ANSWERED);
    }

    private function submitted(): ChoiceAnswers
    {
        return ChoiceAnswers::submitted($this->messageId, $this->getQuestions(), $this->chosen, $this->others);
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
