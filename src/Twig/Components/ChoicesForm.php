<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\ChoiceAnswers;
use App\Chat\ConversationBusyException;
use App\Chat\MessageSender;
use App\Chat\OpenChoices;
use App\Entity\Conversation;
use App\Markdown\Block\AnswerBlock;
use App\Markdown\Block\Choices;
use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use App\Security\ConversationAccess;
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
 * text, before, open, round}). `open` comes from the parent (OpenChoices): the questions of the thread's last bubble, no turn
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

    /** How many questions the conversation asked before this answer (ConversationView::getQuestionsBefore()). */
    #[LiveProp]
    public int $before = 0;

    /** Whether the questions still wait for an answer: the parent says so at each of its renders. */
    #[LiveProp(updateFromParent: true)]
    public bool $open = false;

    /** Changes when the parent opens the form again after an answer (ConversationView::$answers): `open` reaches it then. */
    #[LiveProp(updateFromParent: true)]
    public int $round = 0;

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

    /**
     * The answers left this page: shown as given until the worker stores them with the message. The parent opening the
     * form again means they never were (a turn stopped or lost while queued): they can be sent again.
     */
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

    /**
     * The text cut into its questions, each with its wording, its figures and its answers, and what stands around them:
     * before the first one, after the last one. A question's band is one of two colors in turn, over the whole
     * conversation ($before), so that two in a row are told apart, in one answer or from one answer to the next.
     *
     * @return list<array{segments: non-empty-list<TextSegment>, band: 'odd'|'even'|null}>
     */
    public function getGroups(): array
    {
        $groups = [];
        $group = [];
        $asked = $this->before;
        foreach ($this->getSegments() as $segment) {
            $group[] = $segment;
            if (!$segment->isQuestion()) {
                continue;
            }
            if ($asked === $this->before) {
                [$intro, $group] = $this->introduction($group);
                if ([] !== $intro) {
                    $groups[] = ['segments' => $intro, 'band' => null];
                }
            }
            $groups[] = ['segments' => $group, 'band' => 0 === ++$asked % 2 ? 'even' : 'odd'];
            $group = [];
        }
        if ([] !== $group) {
            $groups[] = ['segments' => $group, 'band' => null];
        }

        return $groups;
    }

    /**
     * What comes before the first question, which may be a whole lesson: all but the last Markdown piece's wording and
     * what follows it (a figure, the answers).
     *
     * @param non-empty-list<TextSegment> $group
     *
     * @return array{0: list<TextSegment>, 1: non-empty-list<TextSegment>}
     */
    private function introduction(array $group): array
    {
        $last = array_find_key(array_reverse($group, true), static fn (TextSegment $segment): bool => !$segment->type instanceof AnswerBlock);
        if (null === $last) {
            return [[], $group];
        }
        $cut = $this->textSegments->beforeWording($group[$last]);
        $wording = array_pop($cut) ?? $group[$last];

        return [[...\array_slice($group, 0, $last), ...$cut], [$wording, ...\array_slice($group, $last + 1)]];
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

        return $given ?? ($this->sent && !$this->open ? $this->submitted() : null);
    }

    public function isAnswerable(): bool
    {
        return $this->open;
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
        if ($this->sent && !$this->open) {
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

        $refusal = $this->sender->refusal($conversation->getOwner(), $conversation->getConnector(), $conversation);
        if (null === $refusal) {
            try {
                $this->sender->send($conversation, $answers->text($this->getQuestions(), $this->translator), answers: $answers);
            } catch (ConversationBusyException) {
                $refusal = MessageSender::BUSY;
            }
        }
        if (null !== $refusal) {
            $this->error = 'chat.'.$refusal;

            return;
        }
        $this->sent = true;
        // Frozen right away; the conversation then shows the new turn, and opens the form again if it never ran.
        $this->open = false;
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
