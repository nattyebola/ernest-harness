<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\ChoiceAnswers;
use App\Chat\TurnMarker;
use App\Chat\TurnStopper;
use App\Entity\Conversation;
use App\Entity\Turn;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\LiveComponentHydrator;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;
use Twig\Environment;

/**
 * The agent's questions with choices: a ```choices
 * block of the last answer becomes a form, its answers go as the next message (a new turn) and stay ticked once the
 * worker stored them; a ```svg block is shown as an image.
 */
final class ChoicesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private const string QUIZ = <<<'MD'
        Two questions on your notes.

        **1.** Are these lines parallel?

        ```svg
        <svg viewBox="0 0 100 50"><title>Two lines</title><line x1="0" y1="10" x2="100" y2="10" stroke="black"/><line x1="0" y1="40" x2="100" y2="40" stroke="black"/></svg>
        ```

        ```choices
        - Yes
        - No
        ```

        **2.** Which numbers are even?

        ```choices
        [ ] 4
        [ ] 7
        [ ] 10
        ...
        ```
        MD;

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = new User();
        $this->owner->setEmail('choices@example.test');
        $this->owner->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($this->owner, 'a-strong-password');
        $users->save($this->owner);
        $this->client->loginUser($this->owner);
    }

    /**
     * A conversation whose last answer is $text (then the messages $after), with that answer's stored message.
     *
     * @return array{0: Conversation, 1: AssistantMessage}
     */
    private function conversation(string $text, MessageInterface ...$after): array
    {
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Notes', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        $answer = Message::ofAssistant($text);
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question('Quiz me', '019a0000-0000-7000-8000-000000000001'),
            $answer,
            ...$after,
        ));

        return [$conversation, $answer];
    }

    /**
     * @param array{0: Conversation, 1: AssistantMessage} $asked
     */
    private function form(array $asked, bool $open = true): TestLiveComponent
    {
        [$conversation, $answer] = $asked;

        return $this->createLiveComponent('ChoicesForm', [
            'id' => 'choices-'.$answer->getId()->toRfc4122(),
            'conversationId' => $conversation->getId()->toRfc4122(),
            'messageId' => $answer->getId()->toRfc4122(),
            'text' => $answer->asText(),
            'open' => $open,
        ], $this->client);
    }

    private function page(Conversation $conversation): Crawler
    {
        return $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
    }

    /**
     * @return list<Turn> turns queued since the test began
     */
    private function turns(): array
    {
        self::assertQueuedMessageCount(\count($turns = self::getContainer()->get(TurnRepository::class)->findAll()), 'async', AgentTurn::class);

        return $turns;
    }

    public function testTheLastAnswerShowsItsQuestionsAsAFormAndItsFigureAsAnImage(): void
    {
        [$conversation] = $this->conversation(self::QUIZ);
        $crawler = $this->page($conversation);
        self::assertResponseIsSuccessful();

        $fieldsets = $crawler->filter('form.chat-choices-form fieldset.chat-choices');
        self::assertCount(2, $fieldsets);
        self::assertSame('Question 1 of 2', $fieldsets->eq(0)->filter('legend')->text());
        self::assertNull($fieldsets->eq(0)->attr('disabled'));
        self::assertCount(2, $fieldsets->eq(0)->filter('input[type="radio"][data-model="norender|chosen.0"]'));
        self::assertCount(3, $fieldsets->eq(1)->filter('input[type="checkbox"][data-model="norender|chosen.1"]'));
        self::assertSame('Another answer (optional)', $fieldsets->eq(1)->filter('label.chat-choices-other-label')->text());
        // Each question with its wording, on a band of two colors in turn; the page stops following at the first one.
        self::assertSame(['odd', 'even'], $this->bands($crawler));
        self::assertStringContainsString('Are these lines parallel?', $crawler->filter('.chat-question-odd')->text());
        self::assertCount(1, $crawler->filter('.chat-question-odd img.markdown-figure-image'), 'The figure belongs to its question.');
        self::assertStringNotContainsString('Two questions on your notes.', $crawler->filter('.chat-question-odd')->text(), 'What introduces the questions is not one.');
        self::assertStringContainsString('Two questions on your notes.', $crawler->filter('.chat-choices-form')->text());
        self::assertStringContainsString('Which numbers are even?', $crawler->filter('.chat-question-even')->text());
        self::assertCount(1, $crawler->filter('[data-follow-stop]'));
        self::assertNotNull($fieldsets->eq(0)->attr('data-follow-stop'));
        self::assertSame('Send my answers', $crawler->filter('.chat-choices-submit button[type="submit"]')->text());

        // The figure: an image (no inline SVG, no script), named by its <title>, its code under "Show the code".
        $image = $crawler->filter('.chat-choices-form img.markdown-figure-image');
        self::assertCount(1, $image);
        self::assertSame('Two lines', $image->attr('alt'));
        $enlarge = $crawler->filter('.markdown-figure button.markdown-enlarge[data-enlarge="copy"]');
        self::assertCount(1, $enlarge->filter('img.markdown-figure-image'), 'The figure is the button that enlarges it.');
        self::assertSame('Two lines', $enlarge->attr('data-enlarge-title'));
        self::assertSame(['Show the code'], $crawler->filter('.markdown-figure-actions button')->each(static fn (Crawler $button): string => $button->text()));
        $svg = base64_decode(substr((string) $image->attr('src'), \strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $svg, 'The namespace an image needs is added.');
        self::assertCount(0, $crawler->filter('.chat-choices-form svg line'));
        self::assertStringContainsString('<title>Two lines</title>', $crawler->filter('.markdown-figure .collapse pre[data-lang]')->text());
    }

    public function testTheAnswersGoAsTheNextMessageAndStayTickedOnceStored(): void
    {
        $asked = $this->conversation(self::QUIZ);
        $form = $this->form($asked)
            ->set('chosen.0', '1')
            ->set('chosen.1', ['0', '2'])
            ->set('others.1', "  because they\nend in 0, 2, 4…  ")
            ->call('answer');
        self::assertResponseIsSuccessful();

        $turns = $this->turns();
        self::assertCount(1, $turns);
        self::assertSame("1. No\n2. 4, 10 — because they end in 0, 2, 4…", $turns[0]->getQuestion());
        $answers = $turns[0]->getAnswers();
        self::assertInstanceOf(ChoiceAnswers::class, $answers);
        self::assertSame($asked[1]->getId()->toRfc4122(), $answers->asked);
        self::assertSame([['chosen' => [1], 'other' => ''], ['chosen' => [0, 2], 'other' => "because they\nend in 0, 2, 4…"]], $answers->answers);
        self::assertNotNull($form->getEmittedEvent($form->render(), 'choices:answered'), 'The conversation shows the new turn.');

        // Right after: frozen with what was sent, nothing can be sent twice.
        $crawler = $form->render()->crawler();
        self::assertCount(2, $crawler->filter('fieldset.chat-choices[disabled]'));
        self::assertCount(0, $crawler->filter('.chat-choices-submit'));
        $form->call('answer');
        self::assertCount(1, $this->turns(), 'Still the first one only.');

        // Once the worker stored the question with its answers (TurnMarker), any page shows them ticked.
        [$conversation, $answer] = $asked;
        $store = self::getContainer()->get(MessageStoreInterface::class);
        $bag = $store->load($conversation->getId());
        $store->save($bag->with(TurnMarker::question($turns[0]->getQuestion(), $turns[0]->getId(), $answers)));
        $crawler = $this->form([$conversation, $answer], open: false)->render()->crawler();
        self::assertSame(['1'], $crawler->filter('fieldset.chat-choices')->eq(0)->filter('input:checked')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSame(['0', '2'], $crawler->filter('fieldset.chat-choices')->eq(1)->filter('input:checked')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSame("because they\nend in 0, 2, 4…", $crawler->filter('textarea')->text(normalizeWhitespace: false));
        self::assertSame('Answer sent.', $crawler->filter('.chat-choices-sent')->text());

        // The question is the conversation's last message now: the form is no longer open there.
        $page = $this->page($conversation);
        self::assertCount(2, $page->filter('fieldset.chat-choices[disabled]'));
    }

    /**
     * Stopped while queued, the turn never stored its question: the questions still wait, and the form the user sees
     * (not reloaded) takes their answers again.
     */
    public function testAnswersWhoseTurnWasStoppedWhileQueuedCanBeSentAgain(): void
    {
        $asked = $this->conversation(self::QUIZ);
        $form = $this->form($asked)->set('chosen.0', '1')->call('answer');
        self::assertCount(0, $form->render()->crawler()->filter('.chat-choices-submit'));

        self::assertTrue(self::getContainer()->get(TurnStopper::class)->stop($asked[0]));
        $crawler = $this->openedByParent($form);
        self::assertCount(0, $crawler->filter('fieldset.chat-choices[disabled]'));
        self::assertCount(1, $crawler->filter('.chat-choices-submit'));
        self::assertCount(0, $crawler->filter('.chat-choices-sent'));
        self::assertStringContainsString('"chosen":["1",[]]', (string) $crawler->filter('[data-live-props-value]')->attr('data-live-props-value'), 'What was ticked stays.');

        $form->call('answer');
        self::assertCount(0, $form->render()->crawler()->filter('.chat-choices-submit'));
        $active = self::getContainer()->get(TurnRepository::class)->active($asked[0]->getId());
        self::assertSame("1. No\n2. (no answer)", $active?->getQuestion());
    }

    /**
     * The turn ended before the conversation rendered the form closed: its props look the same to Live, which skips
     * such a child, yet the form must open again.
     */
    public function testAFormWhoseTurnEndedAtOnceIsOpenedAgain(): void
    {
        [$conversation] = $this->conversation(self::QUIZ);
        $view = $this->page($conversation)->filter('#conversation');
        $form = $view->filter('[id^="choices-"][data-live-fingerprint-value]');
        $request = ['props' => json_decode((string) $view->attr('data-live-props-value'), true, flags: \JSON_THROW_ON_ERROR), 'children' => [
            (string) $form->attr('id') => ['fingerprint' => $form->attr('data-live-fingerprint-value'), 'tag' => 'div'],
        ]];

        // No turn left when the view hears of the answers.
        $this->client->request('POST', '/_components/ConversationView/answered', ['data' => json_encode($request, \JSON_THROW_ON_ERROR)]);
        self::assertResponseIsSuccessful();
        $child = $this->client->getCrawler()->filter('#'.$form->attr('id'));
        self::assertStringContainsString('"open":true', (string) $child->attr('data-live-props-updated-from-parent-value'));

        // Any other render leaves the form alone.
        $this->client->request('POST', '/_components/ConversationView', ['data' => json_encode($request, \JSON_THROW_ON_ERROR)]);
        self::assertNull($this->client->getCrawler()->filter('#'.$form->attr('id'))->attr('data-live-props-updated-from-parent-value'));
    }

    /**
     * What the browser sends when ConversationView renders again and opens its form (TestLiveComponent has no way to):
     * the props the parent may change, signed for this child (its id).
     */
    private function openedByParent(TestLiveComponent $form): Crawler
    {
        $child = $form->render()->crawler()->filter('[data-live-props-value]');
        $fromParent = self::getContainer()->get('ux.live_component.component_hydrator')
            ->addChecksumToData(['open' => true], 'ChoicesForm', LiveComponentHydrator::CHECKSUM_SLOT_PROPS_FROM_PARENT, (string) $child->attr('id'));
        $props = json_decode((string) $child->attr('data-live-props-value'), true, flags: \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/_components/ChoicesForm', ['data' => json_encode(['props' => $props, 'propsFromParent' => $fromParent], \JSON_THROW_ON_ERROR)]);
        self::assertResponseIsSuccessful();

        return $form->render()->crawler();
    }

    /**
     * The colors of the questions' bands, in order.
     *
     * @return list<string>
     */
    private function bands(Crawler $page): array
    {
        return $page->filter('.chat-choices-form > .chat-question')->each(static fn (Crawler $group): string => str_replace('chat-question chat-question-', '', (string) $group->attr('class')));
    }

    /**
     * The bands alternate over the whole conversation, whether an answer asks several questions or one.
     */
    public function testTheBandsAlternateFromOneAnswerToTheNext(): void
    {
        $block = "```choices\n- Yes\n- No\n```";
        [$conversation] = $this->conversation(
            "One?\n\n$block\n\nTwo?\n\n$block\n\nThree?\n\n$block\n\nTake your time.",
            TurnMarker::question('Yes', '019a0000-0000-7000-8000-000000000002'),
            Message::ofAssistant("Well done.\n\n### Next\n\nFour, see [it][1]?\n\n$block\n\n[1]: https://example.test/it"),
            TurnMarker::question('No', '019a0000-0000-7000-8000-000000000003'),
            Message::ofAssistant('No question here.'),
            TurnMarker::question('Go on', '019a0000-0000-7000-8000-000000000004'),
            Message::ofAssistant("Five?\n\n$block"),
        );
        $page = $this->page($conversation);
        self::assertSame(['odd', 'even', 'odd', 'even', 'odd'], $this->bands($page));

        $forms = $page->filter('.chat-choices-form');
        self::assertStringEndsWith('Take your time.', $forms->eq(0)->text(), 'What follows the last question stays, on no band.');
        self::assertStringNotContainsString('Take your time.', $forms->eq(0)->filter('.chat-question')->last()->text());
        // The wording keeps its heading, and its links find their definition once cut from the rest.
        $fourth = $forms->eq(1)->filter('.chat-question');
        self::assertSame('Next', $fourth->filter('h3')->text());
        self::assertSame('https://example.test/it', $fourth->filter('a')->attr('href'));
        self::assertStringNotContainsString('Well done.', $fourth->text());
        self::assertStringContainsString('Well done.', $forms->eq(1)->text());
    }

    /**
     * While the answer is written, the page already stops at its first question: a skeleton, then the form.
     */
    public function testTheFirstQuestionIsMarkedWhileWritten(): void
    {
        $running = self::getContainer()->get(Environment::class)->render('chat/_segments.html.twig', [
            'text' => "One?\n\n```choices\n- Yes\n- No\n```\n\n```math\nx\n```\n\nTwo?\n\n```choices\n- Ye",
            'writing' => true,
            'prefix' => 'writing-0',
        ]);
        $pending = new Crawler($running)->filter('[data-answer-pending]');
        self::assertCount(3, $pending);
        self::assertSame(['', null, null], $pending->each(static fn (Crawler $block): ?string => $block->attr('data-follow-stop')));
    }

    public function testALoneQuestionIsAnsweredByItsButton(): void
    {
        $asked = $this->conversation("Which language?\n\n```choices\n- English\n- Spanish\n```");
        $buttons = $this->page($asked[0])->filter('.chat-choices-lone button[data-live-action-param="choose"]');
        self::assertSame(['English', 'Spanish'], $buttons->each(static fn (Crawler $button): string => $button->text()));
        self::assertSame('1', $buttons->eq(1)->attr('data-live-option-param'));
        self::assertSelectorExists('.chat-choices-lone[data-follow-stop]');
        self::assertSelectorExists('.chat-question-odd > .chat-choices-lone');

        $this->form($asked)->call('choose', ['option' => 1]);
        $turns = $this->turns();
        self::assertCount(1, $turns);
        self::assertSame('Spanish', $turns[0]->getQuestion());
    }

    public function testNothingChosenOrAForgedValueSendsNothing(): void
    {
        $asked = $this->conversation(self::QUIZ);
        $form = $this->form($asked)->call('answer');
        self::assertCount(0, $this->turns());
        self::assertSame('Choose or type an answer first.', $form->render()->crawler()->filter('.chat-choices-feedback .alert')->text());

        // An option that does not exist, a second one for a one-answer question, a free answer where none is offered.
        $this->form($asked)->set('chosen.0', ['0', '1'])->set('chosen.1', ['9'])->set('others.0', 'mine')->call('answer');
        $turns = $this->turns();
        self::assertCount(1, $turns);
        self::assertSame("1. Yes\n2. (no answer)", $turns[0]->getQuestion());
    }

    public function testQuestionsPassedOverAreFrozenAndRefused(): void
    {
        // The user wrote in the composer instead: the questions no longer wait for an answer.
        $asked = $this->conversation(self::QUIZ, TurnMarker::question('Never mind', '019a0000-0000-7000-8000-000000000002'), Message::ofAssistant('Fine.'));
        $page = $this->page($asked[0]);
        self::assertCount(2, $page->filter('fieldset.chat-choices[disabled]'));
        self::assertCount(0, $page->filter('.chat-choices-submit'));
        self::assertCount(0, $page->filter('[data-follow-stop]'), 'Nothing waits: the page opens at its end.');

        // An older page that still shows them open: refused, nothing sent.
        $form = $this->form($asked)->set('chosen.0', '0')->call('answer');
        self::assertCount(0, $this->turns());
        self::assertStringContainsString('no longer wait for an answer', $form->render()->crawler()->filter('.chat-choices-feedback')->text());
    }

    /**
     * A message sent from another tab right before: its turn may fail and leave the questions open, so the answers are
     * kept, only the sending is refused.
     */
    public function testAnswersSentWhileATurnRunsAreRefused(): void
    {
        $asked = $this->conversation(self::QUIZ);
        $form = $this->form($asked)->set('chosen.0', '0');
        self::getContainer()->get(TurnRepository::class)->add($asked[0], '019a0000-0000-7000-8000-000000000002', 'Never mind');

        $form->call('answer');
        $crawler = $form->render()->crawler();

        self::assertQueuedMessageCount(0, 'async', AgentTurn::class);
        self::assertStringContainsString('has not finished answering', $crawler->filter('.chat-choices-feedback')->text());
        self::assertStringContainsString('"chosen":["0",[]]', (string) $crawler->filter('[data-live-props-value]')->attr('data-live-props-value'), 'What was ticked stays.');
        self::assertCount(1, $crawler->filter('.chat-choices-submit'), 'To be sent again once the turn ended.');
    }

    public function testAnotherAccountCannotAnswer(): void
    {
        $asked = $this->conversation(self::QUIZ);
        $other = new User();
        $other->setEmail('other@example.test');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($other, 'a-strong-password');
        $users->save($other);
        $form = $this->form($asked);
        $this->client->loginUser($other);

        $this->expectException(\Throwable::class);
        $form->set('chosen.0', '0')->call('answer');
    }
}
