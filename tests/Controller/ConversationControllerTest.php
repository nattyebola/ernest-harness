<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\ConversationTopic;
use App\Chat\Guard\EmptyAnswer;
use App\Chat\MessageSender;
use App\Chat\TurnFailure;
use App\Chat\TurnProgress;
use App\Chat\TurnRetry;
use App\Chat\TurnStatus;
use App\Context\Compaction;
use App\Context\ConversationCompactor;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\Turn;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Model\ModelAvailability;
use App\OpenRouter\OpenRouterBilling;
use App\OpenRouter\OpenRouterResultConverter;
use App\Repository\ConversationRepository;
use App\Repository\TurnRepository;
use App\Tests\AssertsIcons;
use App\Tests\Attachment\TestPhotos;
use App\Tests\Isolation\TestFiles;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Twig\Components\ConversationView;
use App\Twig\Components\FilesButton;
use App\User\UserManager;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;
use Twig\Environment;

final class ConversationControllerTest extends WebTestCase
{
    use AssertsIcons;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private string $local;
    private string $paid;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->local = self::ollama();
        $this->paid = self::openRouter();
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('fr');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    private function conversationOf(User $owner): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, 'Question', $this->local);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        return $conversation;
    }

    /**
     * @return list<Turn> the turns queued, each with its message
     */
    private function dispatchedTurns(): array
    {
        $turns = [];
        foreach (self::getQueuedMessages('async') as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof AgentTurn) {
                $turns[] = self::getContainer()->get(TurnRepository::class)->get($message->turnId) ?? self::fail('A message without its turn.');
            }
        }

        return $turns;
    }

    public function testCreatingAConversationQueuesTheFirstTurn(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));
        $this->client->request('GET', '/');
        self::assertSelectorExists('.composer-agent > #message_connector', 'The home page is a new conversation.');
        self::assertCount(0, self::getContainer()->get(ConversationRepository::class)->findAll(), 'Nothing stored before the first message.');

        $this->newConversation(['connector' => $this->local, 'text' => 'Que contient le workspace ?']);

        self::assertResponseRedirects();
        $turns = $this->dispatchedTurns();
        self::assertCount(1, $turns, 'The turn goes to Messenger: the HTTP request does not wait for the model.');
        self::assertSame('Que contient le workspace ?', $turns[0]->getQuestion());
        self::assertStringNotContainsString('pending', (string) $this->client->getResponse()->headers->get('Location'), 'No more URL parameter that would outlive the turn.');
        self::assertStringEndsWith('#latest', (string) $this->client->getResponse()->headers->get('Location'), 'Opened at the end of the thread, above the docked composer.');
        self::assertCount(1, self::getContainer()->get(ConversationRepository::class)->findAll());

        // The waiting bubble comes from the database: it is there during the turn, even after a reload…
        $this->client->followRedirect();
        self::assertSelectorExists('#turn-'.$turns[0]->getId());
        // Turbo focuses the #latest anchor it scrolls to: the anchor hands the focus on to the composer's text area
        // (assets/live/focus.js), which had it on the page before.
        self::assertSelectorExists('#latest[data-focus-after-render="message_text_0"]');
        self::assertSelectorExists('#message-form textarea#message_text_0[autofocus]');
        $this->client->reload();
        self::assertSelectorExists('#turn-'.$turns[0]->getId());

        self::assertSelectorTextContains('#turn-'.$turns[0]->getId(), 'Que contient le workspace ?', 'The question shows before the worker stores it.');
        // "This turn runs on this page" (speech_controller.js reads its bubble without a click once over): never in
        // Turbo's cached copy, whose preview or Back would say so for a turn long over.
        self::assertSelectorExists(\sprintf('#turn-%s [data-controller="speech"][data-speech-running-value="true"][data-turbo-temporary]', $turns[0]->getId()));

        // … and disappears once the turn is finished (what the worker does).
        self::getContainer()->get(TurnProgress::class)->finish($turns[0]->getId(), TurnStatus::Finished, from: TurnStatus::active());
        $this->client->reload();
        self::assertSelectorNotExists('#turn-'.$turns[0]->getId());
    }

    public function testAConversationCanStartWithAnAttachmentTitledByTheTextAlone(): void
    {
        $owner = $this->user('marie@example.com');
        $this->client->loginUser($owner);
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        new Filesystem()->dumpFile($path, 'Le volcan crache de la lave.');

        $this->newConversation(['connector' => $this->local, 'text' => 'Résume ce fichier'], [new UploadedFile($path, 'notes.txt', null, null, true)]);

        self::assertResponseRedirects();
        $conversation = self::getContainer()->get(ConversationRepository::class)->findAll()[0];
        self::assertSame('Résume ce fichier', $conversation->getTitle());
        self::assertSame("Résume ce fichier\n\nAttached file: scratch/notes.txt", $this->dispatchedTurns()[0]->getQuestion());
        $workspace = self::getContainer()->get(Workspace::class);
        self::assertStringEqualsFile($workspace->conversationDirectoryOf($owner, $conversation->getId()).'/notes.txt', 'Le volcan crache de la lave.');
    }

    public function testANulBytePastedInTheMessageLeavesTheTitleAndTheTurn(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));

        // PostgreSQL refuses a NUL byte in text and jsonb: NulByteRemovalExtension removes it from every text field.
        $this->newConversation(['connector' => $this->local, 'text' => "Bon\0jour"]);

        self::assertResponseRedirects();
        self::assertSame('Bonjour', self::getContainer()->get(ConversationRepository::class)->findAll()[0]->getTitle());
        self::assertSame('Bonjour', $this->dispatchedTurns()[0]->getQuestion());
    }

    public function testARefusedAttachmentCreatesNoConversation(): void
    {
        $owner = $this->user('marie@example.com');
        $this->client->loginUser($owner);
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');

        $rendered = $this->newConversation(['connector' => $this->local, 'text' => 'Regarde la vidéo'], [new UploadedFile($path, 'video.mp4', null, \UPLOAD_ERR_INI_SIZE, true)])->render()->crawler();

        self::assertCount(0, self::getContainer()->get(ConversationRepository::class)->findAll());
        self::assertSame([], $this->dispatchedTurns());
        self::assertStringContainsString('video.mp4: too large', $rendered->filter('.text-danger-emphasis')->text());
        self::assertDirectoryDoesNotExist(self::getContainer()->get(Workspace::class)->directoryOf($owner).'/conversations');
    }

    public function testAHandForgedModelIsRefusedAndCreatesNothing(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));

        $this->expectException(UnprocessableEntityHttpException::class);
        try {
            $this->newConversation(['connector' => $this->paid, 'text' => 'Bonjour']);
        } finally {
            self::assertCount(0, self::getContainer()->get(ConversationRepository::class)->findAll());
            self::assertSame([], $this->dispatchedTurns());
        }
    }

    private function view(Conversation $conversation): TestLiveComponent
    {
        return $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client);
    }

    /**
     * Sends the first message from the home page (NewConversation), with files chosen under the text area.
     *
     * @param array{connector: string, text: string} $message
     * @param list<UploadedFile>                     $attachments
     */
    private function newConversation(array $message, array $attachments = []): TestLiveComponent
    {
        $component = $this->createLiveComponent('NewConversation', [], $this->client)->submitForm(['message' => $message]);

        return $component->call('send', files: [] === $attachments ? [] : [MessageSender::ATTACHMENTS => $attachments]);
    }

    public function testSendingShowsTheQuestionAndAWaitingTurnRightAway(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $rendered = $this->view($conversation)->submitForm(['message' => ['text' => 'Et ensuite ?']], 'send')->render()->crawler();

        $turns = $this->dispatchedTurns();
        self::assertCount(1, $turns, 'The turn goes to Messenger: the action does not wait for the model.');
        self::assertSame('Et ensuite ?', $turns[0]->getQuestion());
        $turn = $rendered->filter('#turn-'.$turns[0]->getId());
        self::assertCount(1, $turn, 'The running turn is a Turn child, re-rendered alone by the worker\'s signals.');
        self::assertStringContainsString('Et ensuite ?', $turn->filter('.chat-user')->text());
        self::assertSame('', $rendered->filter('textarea[name="message[text]"]')->text(), 'The form is emptied for the next message.');
        // A new text area (new id) after each send: the anchor names it, for a visit to #latest from now on.
        self::assertCount(1, $rendered->filter('textarea#message_text_1'));
        self::assertSame('message_text_1', $rendered->filter('#latest')->attr('data-focus-after-render'));
    }

    /**
     * One turn at a time: the next message can be written while a turn runs, not sent. The button says so; a page that
     * does not know yet (another tab, a double send) is refused by the server, its text and files kept.
     */
    public function testAMessageSentWhileATurnRunsIsRefusedAndNothingIsLost(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $view = $this->view($conversation);
        $send = $view->render()->crawler()->filter('#message-form button.composer-send');
        self::assertNull($send->attr('disabled'));
        self::assertSame('addAttribute(disabled)', $send->attr('data-loading'));
        self::getContainer()->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Compte les fichiers');
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        new Filesystem()->dumpFile($path, 'Le volcan crache de la lave.');

        $rendered = $view->submitForm(['message' => ['text' => 'Et les dossiers ?']])
            ->call('send', files: [MessageSender::ATTACHMENTS => [new UploadedFile($path, 'notes.txt', null, null, true)]])->render()->crawler();

        self::assertSame([], $this->dispatchedTurns());
        self::assertSame('Ernest has not finished answering: wait for the answer, or stop it, before sending.', $rendered->filter('.composer-feedback[role="status"] .alert-warning')->text());
        self::assertSame('Et les dossiers ?', $rendered->filter('textarea#message_text_0:not([disabled])')->text(), 'Still there, in the same text area.');
        self::assertCount(1, $rendered->filter('input#attachments-0'), 'The same input: the browser keeps its files (attachments_controller.js).');
        self::assertSame('true', $rendered->filter('[data-controller="attachments"]')->attr('data-attachments-keep-value'));
        self::assertFileDoesNotExist(self::getContainer()->get(Workspace::class)->conversationDirectoryOf($owner, $conversation->getId()).'/notes.txt');
        self::assertCount(1, $rendered->filter('#turn-0193d1a0-0000-7000-8000-000000000001'), 'The page shows the turn it did not know.');
        $send = $rendered->filter('#message-form button.composer-send');
        self::assertNotNull($send->attr('disabled'), 'Ctrl+Enter follows it (submit_shortcut_controller.js).');
        self::assertNull($send->attr('data-loading'), 'Live would enable it again after any request.');
        self::assertCount(1, $rendered->filter('#message-form .composer-stop'));

        self::getContainer()->get(TurnProgress::class)->finish('0193d1a0-0000-7000-8000-000000000001', TurnStatus::Finished, from: TurnStatus::active());
        $view->call('send');
        self::assertSame('Et les dossiers ?', $this->dispatchedTurns()[0]->getQuestion(), 'Sent as it was typed.');
    }

    /**
     * No turn is an answer too: read again, a turn sent meanwhile from another page would show next to an open form.
     */
    public function testARenderReadsTheActiveTurnOnce(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $component = $this->view($conversation)->component();
        self::assertInstanceOf(ConversationView::class, $component);

        self::assertNull($component->getActive());
        self::getContainer()->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Depuis un autre onglet');
        self::assertNull($component->getActive(), 'The same state for the whole render.');
        $component->answered();
        self::assertNotNull($component->getActive(), 'Read again once the conversation changed.');
    }

    /**
     * The worker's signals re-render the view after a send (end of turn): the emptied text area must not come
     * back as invalid ("This value should not be blank") when nobody submitted anything.
     */
    public function testARenderAfterASendDoesNotFlagTheEmptiedTextArea(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $rendered = $this->view($conversation)->submitForm(['message' => ['text' => 'Et ensuite ?']], 'send')->refresh()->render()->crawler();

        self::assertStringContainsString('Et ensuite ?', $rendered->filter('.chat-user')->text(), 'Sent: the running turn shows its question.');
        self::assertCount(0, $rendered->filter('.is-invalid, .invalid-feedback'));
    }

    /**
     * Sent with Ctrl+Enter, the text area still has the focus: when the new one takes it, the browser fires a change
     * event and Live sends the emptied field back as validated. The composer is validated
     * only when sent.
     */
    public function testAFieldMarkedValidatedByTheBrowserAfterASendIsNotFlagged(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $view = $this->view($conversation)->submitForm(['message' => ['text' => 'Et ensuite ?']], 'send');
        self::assertCount(1, $this->dispatchedTurns());
        $rendered = $view->set('validatedFields', ['message.text'])->render()->crawler();

        self::assertCount(0, $rendered->filter('.is-invalid, .invalid-feedback'));
    }

    /**
     * "For the context": the file is stored in scratch/ and named in the message, the model reads it with its tools.
     */
    public function testAnAttachmentIsStoredInScratchAndNamedInTheMessage(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        new Filesystem()->dumpFile($path, 'Le volcan crache de la lave.');

        $view = $this->view($conversation)->submitForm(['message' => ['text' => 'Résume ce fichier']]);
        $view->call('send', files: [MessageSender::ATTACHMENTS => [new UploadedFile($path, 'Exposé.txt', null, null, true)]]);
        $this->assertComponentEmitEvent($view, FilesButton::CHANGED);

        $workspace = self::getContainer()->get(Workspace::class);
        $directory = $workspace->conversationDirectoryOf($owner, $conversation->getId());
        self::assertStringEqualsFile($directory.'/Expose.txt', 'Le volcan crache de la lave.');
        $turns = $this->dispatchedTurns();
        self::assertCount(1, $turns);
        // In the request's language (the session's, set at login: English here, loginUser() sets none).
        self::assertSame("Résume ce fichier\n\nAttached file: scratch/Expose.txt", $turns[0]->getQuestion(), 'With the path the model uses.');
        self::assertSame([], $turns[0]->getAttachments(), 'A text file is only named.');
    }

    /**
     * A phone's photo of a document: kept upright, reduced and without its position, and sent
     * with the turn like a PDF, for a model that reads them; named in the message like any file.
     */
    public function testAPhotoIsKeptReducedWithoutItsPositionAndGoesWithTheTurnLikeAPdf(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $filesystem = new Filesystem();
        $photo = $filesystem->tempnam(TestFiles::directory(), 'upload');
        $filesystem->dumpFile($photo, TestPhotos::withExif(TestPhotos::jpeg(3200, 1600), orientation: 6, extra: 'GPS 48.8566N 2.3522E'));
        $pdf = $filesystem->tempnam(TestFiles::directory(), 'upload');
        $filesystem->dumpFile($pdf, "%PDF-1.4\n%%EOF\n");

        $view = $this->view($conversation)->submitForm(['message' => ['text' => 'Explique ce cours']]);
        $view->call('send', files: [MessageSender::ATTACHMENTS => [new UploadedFile($photo, 'cours.jpg', null, null, true), new UploadedFile($pdf, 'exercices.pdf', null, null, true)]]);

        $turns = $this->dispatchedTurns();
        self::assertCount(1, $turns);
        self::assertSame("Explique ce cours\n\nAttached file: scratch/cours.jpg\nAttached file: scratch/exercices.pdf", $turns[0]->getQuestion());
        self::assertSame(['scratch/cours.jpg', 'scratch/exercices.pdf'], $turns[0]->getAttachments());
        $kept = self::getContainer()->get(Workspace::class)->conversationDirectoryOf($owner, $conversation->getId()).'/cours.jpg';
        self::assertStringNotContainsString('GPS', $filesystem->readFile($kept));
        $size = getimagesize($kept);
        self::assertIsArray($size);
        self::assertSame([800, 1600], [$size[0], $size[1]], 'Upright, 1600 px on its longest side.');
    }

    /**
     * The composer's chips put an eye on a photo or PDF the model will see (attachments_controller.js): the kinds the
     * conversation's model reads, none for a local model nor a model that reads text only.
     */
    public function testTheComposerSaysWhichAttachmentsTheModelWillSee(): void
    {
        MockOllama::$openRouterModels = [...MockOllama::OPEN_ROUTER_MODELS, [
            'id' => 'example/eyes', 'name' => 'Example: Eyes', 'created' => 1795000000, 'context_length' => 200000,
            'architecture' => ['input_modalities' => ['text', 'image', 'file'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000001', 'completion' => '0.000005'],
            'supported_parameters' => ['tools'],
        ]];
        $eyes = self::openRouter('example/eyes', ['example-cloud']);
        $owner = $this->user('marie@example.com');
        $owner->setModelAccess([$eyes => true]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($owner);

        $local = $this->view($this->conversationOf($owner))->render()->crawler()->filter('.composer-files');
        self::assertSame('[]', $local->attr('data-attachments-kinds-value'));

        $seeing = new Conversation(Uuid::v7(), $owner, 'Cours', $eyes);
        self::getContainer()->get(EntityManagerInterface::class)->persist($seeing);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $files = $this->view($seeing)->render()->crawler()->filter('.composer-files');
        self::assertSame('["image","pdf"]', $files->attr('data-attachments-kinds-value'));
        self::assertSame('The model will read this PDF (20 pages at most).', $files->attr('data-attachments-pdf-value'));
        $eye = $files->filter('template[data-attachments-target="seen"]');
        self::assertCount(1, $eye);
        self::assertStringContainsString('aria-hidden="true"', $eye->outerHtml(), 'The eye is decorative: the chip says it in words.');
        MockOllama::reset();
    }

    /**
     * A photo that cannot be reduced (GD cannot read it, or it is too large to decode) would be kept as sent, with its
     * position: refused instead, like a file too large.
     */
    public function testAPhotoThatCannotBeReducedIsRefused(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $filesystem = new Filesystem();
        $photo = $filesystem->tempnam(TestFiles::directory(), 'upload');
        // A JPEG's start and a phone's EXIF, then nothing GD can decode.
        $filesystem->dumpFile($photo, TestPhotos::withExif("\xFF\xD8\xFF\xDB".str_repeat("\x00", 64), orientation: 1, extra: 'GPS 48.8566N 2.3522E'));

        $view = $this->view($conversation)->submitForm(['message' => ['text' => 'Explique ce cours']]);
        $rendered = $view->call('send', files: [MessageSender::ATTACHMENTS => [new UploadedFile($photo, 'cours.jpg', null, null, true)]])->render()->crawler();

        self::assertSame([], $this->dispatchedTurns());
        self::assertStringContainsString('cours.jpg: photo unreadable, or too large to be reduced.', $rendered->filter('#message-form .composer-feedback[role="status"]')->text());
        self::assertFileDoesNotExist(self::getContainer()->get(Workspace::class)->conversationDirectoryOf($owner, $conversation->getId()).'/cours.jpg');
    }

    public function testARefusedAttachmentSendsNothing(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');

        $view = $this->view($conversation)->submitForm(['message' => ['text' => 'Regarde la vidéo']]);
        $rendered = $view->call('send', files: [MessageSender::ATTACHMENTS => [new UploadedFile($path, 'video.mp4', null, \UPLOAD_ERR_INI_SIZE, true)]])->render()->crawler();

        self::assertSame([], $this->dispatchedTurns());
        self::assertStringContainsString('video.mp4: too large', $rendered->filter('#message-form .composer-feedback[role="status"] > #attachments-0-refused-1.text-danger-emphasis')->text(), 'In a live region already on the page: announced.');
        self::assertSame('attachments-0-refused-1', $rendered->filter('#attachments-0[aria-invalid="true"]')->attr('aria-describedby'), 'The file input points at why.');
        self::assertSame('Regarde la vidéo', $rendered->filter('textarea[name="message[text]"]')->text(), 'The text stays, to send again without the file.');
    }

    /**
     * The text area is named by a visually hidden label (the placeholder is only a hint), which
     * follows its id, new after each send; a refused message says why next to it, and the field says it is invalid
     * and points at the error.
     */
    public function testTheMessageFieldIsLabelledAndARefusedMessageSaysWhyNextToIt(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $rendered = $this->view($conversation)->submitForm(['message' => ['text' => 'Et ensuite ?']], 'send')->render()->crawler();
        self::assertSame('Message', $rendered->filter('.composer-text > label.visually-hidden[for="message_text_1"]')->text(), 'After a send: the label follows the field\'s new id.');
        self::assertCount(1, $rendered->filter('textarea#message_text_1:not([aria-invalid]):not([aria-describedby])'));

        foreach ([['', 'should not be blank'], [str_repeat('a', 4001), '4000 characters or less']] as [$text, $error]) {
            $view = $this->view($conversation);
            $this->client->catchExceptions(true);
            $view->submitForm(['message' => ['text' => $text]], 'send');

            self::assertResponseStatusCodeSame(422);
            $html = new Crawler((string) $this->client->getResponse()->getContent());
            $field = $html->filter('textarea[name="message[text]"]');
            self::assertSame('true', $field->attr('aria-invalid'));
            self::assertSame('message_text_0_error1', $field->attr('aria-describedby'));
            self::assertStringContainsString($error, $html->filter('.composer-text > .invalid-feedback#message_text_0_error1')->text(), 'Shown in the composer, not only a red border.');
            self::assertCount(1, $html->filter('.composer-text > label[for="message_text_0"]'));
        }

        // The model's dropdown, when one must be chosen (the new conversation's, with two models to choose from): its
        // toggle names the error. Blank, or a value no item offers (forged by hand).
        // The kernel was rebooted by the requests above: the account is read again from this container's manager.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $marie = $entityManager->find(User::class, $owner->getId());
        self::assertInstanceOf(User::class, $marie);
        self::getContainer()->get(ModelAvailability::class)->setAllowedFor($marie, [$this->local, $this->paid]);
        $entityManager->flush();
        foreach (['', 'not-a-connector'] as $connector) {
            $component = $this->createLiveComponent('NewConversation', [], $this->client);
            $this->client->catchExceptions(true);
            $component->submitForm(['message' => ['connector' => $connector, 'text' => 'Bonjour']], 'send');
            self::assertResponseStatusCodeSame(422);
            $html = new Crawler((string) $this->client->getResponse()->getContent());
            $toggle = $html->filter('.composer-agent > button#message_connector');
            self::assertSame('true', $toggle->attr('aria-invalid'));
            self::assertSame('message_connector_error1', $toggle->attr('aria-describedby'));
            self::assertCount(1, $html->filter('.composer-agent > .invalid-feedback#message_connector_error1'), 'Shown next to it.');
            self::assertCount(1, self::getContainer()->get(ConversationRepository::class)->findAll(), 'No new conversation, only the one of this test.');
        }
    }

    /**
     * The composer's status is a live region that is never display: none, and says the end of a turn
     * (visually hidden) once it replaces "thinking"; a page loaded already idle announces nothing (its text is there
     * from the start).
     */
    public function testTheComposerStatusSaysTheAgentAnsweredOnceTheTurnIsOver(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Bonjour'), Message::ofAssistant('Bonjour !')));
        $this->client->loginUser($owner);

        $status = $this->client->request('GET', '/conversations/'.$conversation->getId())->filter('#message-form .composer-status[role="status"]');
        self::assertSame('Ernest answered.', $status->text());
        self::assertStringContainsString('visually-hidden', (string) $status->attr('class'), 'Idle: no badge on screen.');

        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000002', 'Et ensuite ?');
        $status = $this->view($conversation)->render()->crawler()->filter('#message-form .composer-status[role="status"]');
        self::assertSame('Ernest is thinking…', trim($status->text()));
        self::assertStringNotContainsString('visually-hidden', (string) $status->attr('class'), 'A turn runs: the badge.');
    }

    public function testAnEmptyMessageIsRefusedWithoutQueueingATurn(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $view = $this->view($conversation);
        // After createLiveComponent(), which turns exception catching off: the 422 is the response under test.
        $this->client->catchExceptions(true);
        $view->submitForm(['message' => ['text' => '']], 'send');

        self::assertResponseStatusCodeSame(422, 'Re-rendered with the error.');
        self::assertSame([], $this->dispatchedTurns());
    }

    public function testConversationsArePrivate(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $paul = $this->user('paul@example.com');

        $this->client->loginUser($paul);
        $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertResponseStatusCodeSame(403);

        // Live props are signed, but access is checked on every Live request too: Paul replays Marie's component.
        $this->client->loginUser($marie);
        $view = $this->view($conversation);
        $view->render();
        $this->client->loginUser($paul);
        $this->client->catchExceptions(true);
        $view->submitForm(['message' => ['text' => 'intrusion']], 'send');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->dispatchedTurns());
    }

    /**
     * Regression: with an absolute public URL (http://localhost…), opening the app on 127.0.0.1 crashed
     * the page ("Unable to create authorization cookie for a hub on the different second-level domain").
     */
    public function testChatPageWorksWhateverTheHostAndSubscribesOnThatHost(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        foreach (['127.0.0.1', 'localhost'] as $host) {
            $this->client->request('GET', '/conversations/'.$conversation->getId(), server: ['HTTP_HOST' => $host]);

            self::assertResponseIsSuccessful($host);
            self::assertSelectorExists('turbo-mercure-stream-source[src^="/.well-known/mercure"]');
            $cookie = $this->client->getResponse()->headers->getCookies()[0] ?? null;
            self::assertNotNull($cookie, 'The subscription cookie is set.');
            self::assertNull($cookie->getDomain(), 'No domain: the cookie applies to the page\'s host.');
            self::assertTrue($cookie->isHttpOnly());
        }
    }

    /**
     * The cookie is shared by every tab, so it grants all the owner's conversations, by pattern: granting only the topic
     * of the last conversation opened, a second tab would take the first one's live updates away.
     */
    public function testTheSubscriptionCookieCoversEveryConversationOfItsOwnerOnly(): void
    {
        $owner = $this->user('marie@example.com');
        $first = $this->conversationOf($owner);
        $second = $this->conversationOf($owner);
        $this->conversationOf($this->user('paul@example.com'));
        $this->client->loginUser($owner);

        $this->client->request('GET', '/conversations/'.$first->getId());
        $this->client->request('GET', '/conversations/'.$second->getId());

        self::assertResponseIsSuccessful();
        $src = $this->client->getCrawler()->filter('turbo-mercure-stream-source')->attr('src') ?? '';
        self::assertStringContainsString(rawurlencode(ConversationTopic::of($second)), $src, 'The page listens to its own conversation only.');
        self::assertStringNotContainsString(rawurlencode(ConversationTopic::of($first)), $src);

        $cookies = array_values(array_filter($this->client->getResponse()->headers->getCookies(), static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => str_contains($cookie->getName(), 'mercure')));
        self::assertCount(1, $cookies, 'One subscription cookie, left by the second tab.');
        $cookie = $cookies[0];
        $payload = json_decode(base64_decode(strtr(explode('.', (string) $cookie->getValue())[1] ?? '', '-_', '+/'), true) ?: '', true, flags: \JSON_THROW_ON_ERROR);
        $grants = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('{"match":"https://harness.local/users/'.$owner->getId().'/conversations/*","match_type":"urlpattern"}', $grants, 'The cookie left by the second tab still covers the first conversation.');
        self::assertSame(1, substr_count($grants, 'urlpattern'), 'No other account\'s pattern.');
        // 12 h (mercure.yaml): a page left open through a sleep or a network cut reconnects with a valid token.
        self::assertIsArray($payload);
        self::assertIsNumeric($payload['exp'] ?? null);
        self::assertEqualsWithDelta(time() + 43200, $payload['exp'], 60, 'The JWT lives 12 h, not 1 h.');
        self::assertEqualsWithDelta(time() + 43200, $cookie->getExpiresTime(), 60, 'And so does the cookie.');
    }

    public function testTheThreadShowsEachCompactionWhereItHappenedWithWhatTheAgentKept(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $bag = MessageBag::forId($conversation->getId(), ...[
            Message::ofUser('Premier tour'),
            Message::ofAssistant('Voici les totaux : 2023 = 1 234.56'),
            Message::ofUser('Deuxième tour'),
            Message::ofAssistant('Laquelle ?'),
            Message::ofUser('Troisième tour'),
            Message::ofAssistant('Fait.'),
        ]);
        // Compaction done at the 5th message (during the third turn), which replaced the first 2.
        $compaction = new Compaction(5, 2, '- l\'utilisateur veut les totaux', 'Voici les totaux : 2023 = 1 234.56');
        $bag->getMetadata()->add(ConversationCompactor::METADATA_KEY, ['summary' => $compaction->summary, 'covered' => 2, 'last_answer' => $compaction->lastAnswer]);
        $bag->getMetadata()->add(ConversationCompactor::HISTORY_KEY, [$compaction->toArray()]);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save($bag);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $thread = $crawler->filter('#thread > *');
        self::assertSame(['chat-user', 'chat-assistant', 'chat-user', 'chat-assistant', 'chat-user', 'chat-compaction', 'chat-assistant'], $thread->each(
            static fn (Crawler $node): string => array_first(array_intersect(explode(' ', (string) $node->attr('class')), ['chat-user', 'chat-assistant', 'chat-compaction'])) ?? '?',
        ), 'The separator follows the message that triggered the compaction.');
        self::assertSelectorTextContains('.chat-compaction summary', '2 messages');
        self::assertStringStartsWith('Context summarized', trim($crawler->filter('.chat-compaction summary')->text()), 'The scissors are an icon, not part of the text.');
        self::assertIcon('bi:scissors', $crawler->filter('.chat-compaction summary svg'));
        self::assertSelectorTextContains('.chat-compaction', 'l\'utilisateur veut les totaux');
        self::assertSelectorTextContains('.chat-compaction', 'Voici les totaux : 2023 = 1 234.56');
    }

    public function testATurnIsOneBubbleWhateverTheWayTheModelWorks(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        // A real case: a native call announced by a sentence, then an answer whose ```shell block ran
        // (the terminal protocol cuts the text after it) and its end, written again after the output.
        $list = new ToolCall('call_1', 'run_command', ['command' => 'ls scratch']);
        $php = new ToolCall('call_2', 'run_command', ['command' => 'php -v']);
        $example = new ToolCall('terminal-1a2b3c4d', 'run_command', ['command' => 'php scratch/demo.php']);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), ...[
            Message::ofUser('Crée un script de démo'),
            Message::ofAssistant('Je regarde ce qui existe :', $list),
            Message::ofToolCall($list, 'rien'),
            Message::ofAssistant($php),
            Message::ofToolCall($php, 'PHP 8.6'),
            Message::ofAssistant("C'est prêt.\n\n## Utilisation\n\n```shell\nphp scratch/demo.php\n```", $example),
            Message::ofToolCall($example, 'Bonjour'),
            Message::ofAssistant('Résultat ci-dessus : le script **fonctionne**.'),
        ]));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['chat-user', 'chat-assistant'], $crawler->filter('#thread > *')->each(
            static fn (Crawler $node): string => array_first(array_intersect(explode(' ', (string) $node->attr('class')), ['chat-user', 'chat-assistant'])) ?? '?',
        ), 'One question, one bubble.');
        // Who speaks, for a screen reader (position and color say it on screen): a visually hidden heading, first in
        // each bubble, under the conversation's h1.
        self::assertSame(['h2 You', 'h2 Ernest'], $crawler->filter('#thread > .chat-msg > .chat-speaker.visually-hidden:first-child')->each(
            static fn (Crawler $node): string => $node->nodeName().' '.$node->text(),
        ));
        // One h1 for the page; a modal has its own (Modern Web Guidance, dialog: a new window), out of the
        // accessibility tree while closed
        self::assertCount(1, $crawler->filterXPath('//h1[not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " modal ")])]'));
        $parts = $crawler->filter('#thread > .chat-bubble > :not(.chat-speaker):not(.chat-copy):not(.chat-copy-status)');
        self::assertSame(['chat-text', 'chat-commands', 'chat-text', 'chat-commands', 'chat-text'], $parts->each(
            static fn (Crawler $node): string => explode(' ', (string) $node->attr('class'))[0],
        ), 'Every text, in order, each run of calls folded between them.');
        self::assertSame(['2 commands', '1 command'], $crawler->filter('#thread .chat-commands > summary')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['run_command', 'run_command', 'run_command'], $crawler->filter('#thread .chat-commands .chat-tool-head code')->each(static fn (Crawler $node): string => $node->text()), 'Unfolded: each call, its tool…');
        self::assertSame(['ls scratch', 'php -v', 'php scratch/demo.php'], $crawler->filter('#thread .chat-commands .chat-tool-arguments pre')->each(static fn (Crawler $node): string => trim($node->text())), '…and its command below.');
        self::assertNull($crawler->filter('#thread .chat-commands')->attr('open'), 'Folded until the user opens it.');
        self::assertSame("C'est prêt. Utilisation", $parts->eq(2)->text(), 'The ```shell block that ran is shown by its tool row only.');
        self::assertSame('Résultat ci-dessus : le script fonctionne.', $parts->eq(4)->text());
    }

    public function testAQuestionIsRenderedAsMarkdownButNothingInItRuns(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), ...[
            // As a browser sends it: CRLF line breaks.
            Message::ofUser("Classe **par taille**\r\npuis supprime le plus vieux\r\n\r\n```bash\nrm -rf scratch\n```\r\n<script>alert(1)</script> ![x](https://attacker.example/p.png)"),
            Message::ofAssistant('Fait.'),
        ]));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $question = $crawler->filter('#thread > .chat-user .markdown');
        self::assertSame('par taille', $question->filter('strong')->text());
        self::assertCount(1, $question->filter('p')->first()->filter('br'), 'A line break typed by the user stays one.');
        self::assertSame('rm -rf scratch', trim($question->filter('pre')->text()), 'A code block is shown, never run: only the model\'s blocks become commands.');
        self::assertCount(0, $question->filter('script, img'), 'Raw HTML is escaped, images are links.');
        self::assertStringContainsString('<script>alert(1)</script>', $question->text());
    }

    public function testALinkInAnAnswerSaysWhereItLeadsAndIsNeverPrefetched(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), ...[
            Message::ofUser('Une source ?'),
            // A text that hides where it leads, and a link to the site that Turbo would prefetch.
            Message::ofAssistant('Voir [la documentation officielle](https://attacker.example/?d=secret) ou [l\'échantillon](/admin/voice/sample?model=x).'),
        ]));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $answer = $crawler->filter('#thread .chat-bubble .chat-text .markdown');
        self::assertSame('false', $answer->attr('data-turbo-prefetch'), 'Turbo never fetches a link of the model on hover.');
        $external = $answer->filter('a[href="https://attacker.example/?d=secret"]');
        self::assertSame('nofollow noopener noreferrer', $external->attr('rel'));
        self::assertSame('(attacker.example)', $answer->filter('a + .markdown-link-host')->text());
        self::assertNull($answer->filter('a[href^="/admin"]')->attr('rel'), 'A relative link is not external.');
        self::assertCount(1, $answer->filter('.markdown-link-host'));
        self::assertSame('false', $crawler->filter('#thread > .chat-user .markdown')->attr('data-turbo-prefetch'));
        self::assertSame('Voir la documentation officielle (attacker.example) ou l\'échantillon.', $answer->text());
        self::assertSame(
            'Voir [la documentation officielle](https://attacker.example/?d=secret) ou [l\'échantillon](/admin/voice/sample?model=x).',
            $crawler->filter('#thread .chat-bubble .chat-copy')->attr('data-clipboard-text-value'),
            'The copy button gives the Markdown as written, without the host.',
        );
    }

    public function testAnEmptyAnswerAndItsRetryShowAsNotesNotAsMessages(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $retry = new TurnRetry(EmptyAnswer::NAME)->message('Tu t\'es arrêté sans répondre.');
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), ...[
            Message::ofUser('Question'),
            new AssistantMessage(new Thinking('Je vais extraire l\'archive puis chercher.')),
            $retry,
            Message::ofAssistant('Voici la réponse.'),
        ]));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['chat-user', 'chat-assistant'], $crawler->filter('#thread > *')->each(
            static fn (Crawler $node): string => array_first(array_intersect(explode(' ', (string) $node->attr('class')), ['chat-user', 'chat-assistant'])) ?? '?',
        ), 'The retry is not a question of the user.');
        self::assertSame(['chat-note', 'chat-note', 'chat-text'], $crawler->filter('#thread > .chat-bubble > :not(.chat-speaker):not(.chat-copy):not(.chat-copy-status)')->each(
            static fn (Crawler $node): string => explode(' ', (string) $node->attr('class'))[0],
        ), 'Empty answer then retry: two notes in the bubble, before the answer.');
        self::assertSelectorTextNotContains('#thread', 'Tu t\'es arrêté sans répondre.');
    }

    public function testALocalModelShowsNoDollarSign(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        // A local answer: tokens reported, no cost (Ollama), nothing in model_call.
        $answer = Message::ofAssistant('Voici la réponse.');
        $answer->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1300, completionTokens: 20));
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Question'), $answer));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#thread', 'Voici la réponse.');
        self::assertCount(0, $crawler->filter('.chat-usage, .chat-turn-usage'), 'No "$" under a local turn nor on the composer.');
    }

    public function testEachTurnAndTheConversationTotalShowWhatTheyCost(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $ls = new ToolCall('call_1', 'run_command', ['command' => 'ls']);
        $call = Message::ofAssistant($ls);
        $call->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1046, completionTokens: 146, cachedTokens: 1000));
        $call->getMetadata()->add(OpenRouterResultConverter::METADATA, ['cost' => 0.0084, 'provider' => 'Alibaba', 'generation' => 'gen-1']);
        $answer = Message::ofAssistant('Voici la réponse.');
        $answer->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1300, completionTokens: 20));
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Question'), $call, Message::ofToolCall($ls, 'a.txt'), $answer));
        // The total reads model_call (agent rounds and compaction summaries), not the messages.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([[0.0084, 1046, 146, 1000], [0.0016, 400, 50, null]] as [$cost, $prompt, $completion, $cached]) {
            $entityManager->persist(new ModelCall(createdAt: new \DateTimeImmutable(), model: 'qwen/qwen4-max', cost: $cost, userId: $owner->getId(), conversationId: $conversation->getId(), promptTokens: $prompt, completionTokens: $completion, cachedTokens: $cached));
        }
        $entityManager->flush();

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $billing = self::getContainer()->get(OpenRouterBilling::class);
        self::assertCount(0, $crawler->filter('#thread .chat-tool .chat-usage, #thread .chat-text .chat-usage'), 'No "$" on the intermediate steps.');
        $turn = $crawler->filter('#thread > .chat-bubble > .chat-turn-usage:last-child .chat-usage');
        // 2,512 tokens × 0.3 Wh / 1,000 = 0.75 Wh, i.e. 0.04 min of a 1,200 W oven; the real price only.
        self::assertSame("Tokens: 2,512\n0.04 min of oven on\n$".round($billing->real(0.0084), 4), $turn->attr('data-bs-title'), 'One "$" per turn, at the foot of its bubble: both calls, the local one without a cost.');
        self::assertSame($turn->attr('data-bs-title'), $turn->attr('aria-label'));
        // The "$" is an icon, decoration: the summary is named by its figures.
        self::assertIcon('bi:currency-dollar', $turn->filter('svg'));
        self::assertSame('', trim($turn->text()));
        // The whole conversation: in the composer's "Context", no "$" on the composer.
        self::assertCount(0, $crawler->filter('.composer .chat-usage'));
        $cost = $crawler->filter('.composer #context-status #context-panel dl.composer-context-figures');
        self::assertSame(['Tokens', '1,642', 'Oven on', '0.02 min', 'Real price', '$'.round($billing->real(0.01), 4)], $cost->filter('dt, dd')->each(static fn (Crawler $cell): string => $cell->text()));
        // A finger has no hover: a tap on the "$" unfolds the same figures (a <details>).
        self::assertSame($turn->attr('data-bs-title'), $crawler->filter('#thread > .chat-bubble > .chat-turn-usage:last-child details.chat-usage-details > .chat-usage-figures')->text(null, false));
    }

    public function testInDebugModeEachStoredBubbleAndToolCallGivesItsMessageId(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $question = Message::ofUser('Question');
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls']);
        $call = Message::ofAssistant($ls);
        $answer = Message::ofAssistant('Voici la réponse.');
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), $question, $call, Message::ofToolCall($ls, 'a.txt'), $answer));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        self::assertTrue(self::getContainer()->getParameter('kernel.debug'), 'The test environment runs in debug mode.');
        $ids = static fn (string $selector): array => $crawler->filter($selector.' .chat-msg-id')->each(
            static fn (Crawler $button): array => [$button->attr('data-bs-title'), $button->attr('data-clipboard-text-value')],
        );
        self::assertSame([[$question->getId()->toRfc4122(), $question->getId()->toRfc4122()]], $ids('#thread .chat-user'));
        self::assertSame([[$call->getId()->toRfc4122(), $call->getId()->toRfc4122()]], $ids('#thread .chat-tool-head'), 'A tool call gives the id of the assistant message carrying it.');
        self::assertSame([[$answer->getId()->toRfc4122(), $answer->getId()->toRfc4122()]], $ids('#thread .chat-text'));
        self::assertSelectorExists('#thread .chat-msg-id[data-controller="clipboard"][data-action="clipboard#copy"][aria-label]');
        // Its "i" is an icon, decoration: no text in the button, the bubble's text stays clean.
        $crawler->filter('#thread .chat-msg-id')->each(static function (Crawler $button): void {
            self::assertIcon('bi:info', $button->filter('svg'));
            self::assertSame('', trim($button->text()));
        });
    }

    public function testEachStoredBubbleCopiesItsMarkdown(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $ls = new ToolCall('0', 'run_command', ['command' => 'ls']);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(),
            Message::ofUser("Combien de **fichiers** ?\n<b>vraiment</b>"),
            Message::ofAssistant('Je regarde.', $ls),
            Message::ofToolCall($ls, 'a.txt'),
            Message::ofAssistant("Un seul :\n\n- `a.txt`"),
        ));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $copies = $crawler->filter('#thread .chat-copy[data-controller="clipboard"][data-action="clipboard#copy"]');
        self::assertSame(
            ["Combien de **fichiers** ?\n<b>vraiment</b>", "Je regarde.\n\nUn seul :\n\n- `a.txt`"],
            $copies->each(static fn (Crawler $button): ?string => $button->attr('data-clipboard-text-value')),
            'One button per bubble, question and answer: the Markdown as written, raw HTML included, without the command.',
        );
        self::assertSame(['Copy as Markdown', 'Copied', 'Copy failed'], [$copies->attr('aria-label'), $copies->attr('data-clipboard-done-value'), $copies->attr('data-clipboard-failed-value')]);
        self::assertSame('', trim($copies->text()), 'Icons only: the bubble\'s text stays clean.');
        // Three decorative icons, one shown by CSS from the controller's state class (copied, copy-failed).
        $copies->each(static function (Crawler $button): void {
            self::assertIcon('bi:copy', $button->filter('svg.chat-copy-idle'));
            self::assertIcon('bi:check2', $button->filter('svg.chat-copy-done'));
            self::assertIcon('bi:x-lg', $button->filter('svg.chat-copy-fail'));
        });
        // The outcome is said aloud by a live region next to each button, always there (empty at rest), outside the
        // button (whose children are not announced).
        $statuses = $crawler->filter('#thread .chat-copy + .chat-copy-status.visually-hidden[role="status"]');
        self::assertCount(2, $statuses);
        self::assertSame('', $statuses->text());
    }

    public function testOnlyATextWithAMathBlockGetsTheMathController(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(),
            Message::ofUser('Pythagore ?'),
            Message::ofAssistant("Le théorème :\n\n```math\na^2 + b^2 = c^2\n```"),
            Message::ofUser('Et avec les anciens délimiteurs ?'),
            Message::ofAssistant('Soit $x^2$, 5 $ ou \\[ e^{i\\pi} + 1 = 0 \\].'),
            Message::ofUser('Et sans formule ?'),
            Message::ofAssistant('Rien à calculer ici : 12 × 7 = 84.'),
        ));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $texts = $crawler->filter('#thread .chat-bubble .chat-text');
        self::assertSame([true, false, false], $texts->each(
            static fn (Crawler $text): bool => 1 === $text->filter('[data-skip-morph] > .markdown[data-controller="math"]')->count(),
        ), 'KaTeX (lazy) only where a ```math block is, in its data-skip-morph wrapper; dollars and \\[ are plain text.');
        self::assertSame("a^2 + b^2 = c^2\n", $texts->eq(0)->filter('pre[data-lang="math"]')->text(null, false), 'The LaTeX as written, until the controller renders it.');
        self::assertCount(0, $texts->eq(2)->filter('[data-skip-morph], [data-controller="math"]'), 'A plain text is morphed by Live like the rest: KaTeX does not run on it again at each re-render.');
        self::assertSame('Rien à calculer ici : 12 × 7 = 84.', $texts->eq(2)->filter('.markdown')->text());
    }

    public function testOnlyAFinalTextWithADiagramGetsTheDiagramController(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $diagram = "Le cycle :\n\n```mermaid\nflowchart LR\n  Mer --> Nuage --> Pluie --> Mer\n```";
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(),
            Message::ofUser("Le cycle de l'eau ?"),
            Message::ofAssistant($diagram),
            Message::ofUser('Et avec une formule ?'),
            Message::ofAssistant("```math\nx^2\n```\n\n```mermaid\npie\n  \"a\" : 1\n```"),
            Message::ofUser('Et sans ?'),
            Message::ofAssistant('Rien à dessiner.'),
        ));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        $texts = $crawler->filter('#thread .chat-bubble .chat-text');
        self::assertSame(['diagram', 'diagram math', null], $texts->each(
            static fn (Crawler $text): ?string => $text->filter('[data-live-ignore] > .markdown')->count() ? $text->filter('.markdown')->attr('data-controller') : null,
        ), 'Mermaid (lazy) only where a diagram block is, KaTeX too when the text has a formula.');
        $wrapper = $texts->eq(0)->filter('[data-live-ignore]');
        self::assertMatchesRegularExpression('/^drawn-[0-9a-f-]{36}$/', (string) $wrapper->attr('id'), 'Matched by its message: Live never draws a stored diagram twice.');
        self::assertCount(0, $texts->eq(0)->filter('[data-skip-morph]'));
        // A skeleton until the controller draws it, the code as written under "Show the
        // code"; the figure's parts as templates, translated
        $pending = $wrapper->filter('[data-answer-pending][aria-busy="true"]');
        self::assertCount(1, $pending);
        self::assertSame('Diagram being prepared', $pending->filter('progress')->attr('aria-label'), 'Busy, and named for screen readers.');
        self::assertCount(3, $pending->filter('[aria-hidden="true"].placeholder-glow > .placeholder'), 'A horizontal flowchart: the room of a row of nodes.');
        self::assertCount(0, $pending->filter('.ratio'));
        self::assertSame("flowchart LR\n  Mer --> Nuage --> Pluie --> Mer\n", $pending->filter('details:not([open]) > pre[data-lang="mermaid"]')->text(null, false));
        self::assertSame('Could not draw it: see the code.', trim($pending->filter('[data-answer-pending-failure][hidden]')->text()), 'Said over the skeleton if the drawing fails.');
        $figure = $wrapper->filter('template[data-diagram-target="figure"]')->html();
        self::assertStringContainsString('<button type="button" class="markdown-diagram-drawing markdown-enlarge" data-diagram-drawing="" data-label="Diagram (its code is under “Show the code”)" aria-label="Enlarge the diagram" data-bs-toggle="modal" data-bs-target="#enlarge-modal" data-enlarge="" data-enlarge-title="Diagram" data-action="diagram#enlarge">', $figure, 'The drawing is the button that enlarges it.');
        self::assertStringNotContainsString('>Enlarge<', $figure, 'No separate "Enlarge" under a diagram.');
        self::assertStringContainsString('Show the code', $figure);
        self::assertCount(1, $wrapper->filter('template[data-diagram-target="failure"]'));
        self::assertSame('Rien à dessiner.', $texts->eq(2)->filter('.markdown')->text());
        // One modal for the page, full screen at every width, named by its title
        self::assertSelectorExists('#enlarge-modal[aria-labelledby="enlarge-modal-title"] .modal-dialog.modal-fullscreen [data-enlarge-body][tabindex="0"]');

        // The same text in a running turn is never drawn (an unclosed block cannot be, and the bubble re-renders every
        // 200 ms): every block a skeleton, its code under "Show the code"
        $progress = self::getContainer()->get(TurnProgress::class);
        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000004', 'Encore ?');
        $turns->claim('0193d1a0-0000-7000-8000-000000000004');
        $store->save($store->load($conversation->getId())->with(Message::ofUser('Encore ?'))->with(Message::ofAssistant($diagram."\n\n```math\nx^2\n```")));
        $turns->begin('0193d1a0-0000-7000-8000-000000000004', 6);
        $progress->text('0193d1a0-0000-7000-8000-000000000004', "Et une carte :\n\n```map\nframe: France\npoint: Lyon");
        $running = $this->view($conversation)->render()->crawler()->filter('#turn-0193d1a0-0000-7000-8000-000000000004');
        self::assertSame(['mermaid-writing-0-2', 'math-writing-0-3'], $running->filter('.chat-text:not(.chat-partial) [data-answer-pending] > details')->each(static fn (Crawler $code): ?string => $code->attr('id')), 'The stored text of the running turn: ids by the part\'s place, kept across re-renders.');
        self::assertCount(1, $running->filter('[data-answer-pending] pre[data-lang="mermaid"]'));
        self::assertCount(1, $running->filter('[data-answer-pending] pre[data-lang="math"]'), 'A formula too.');
        $map = $running->filter('.chat-partial [data-answer-pending]');
        self::assertSame('Map being prepared', $map->filter('progress')->attr('aria-label'), 'The text being written: an unclosed map, never drawn while written.');
        self::assertSame('map-writing-1-2', $map->filter('details')->attr('id'), 'Once stored, this text is the next part: the same id.');
        self::assertSame("frame: France\npoint: Lyon", trim($map->filter('pre')->text(null, false)));
        self::assertCount(0, $running->filter('.markdown-map, [data-controller~="diagram"], [data-controller~="math"], [data-live-ignore], [data-skip-morph]'));
    }

    public function testNoMessageIdIsShownWhenTheParameterIsOff(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $id = Uuid::v7()->toRfc4122();

        self::assertSame('', trim($twig->render('chat/_message_id.html.twig', ['id' => $id, 'message_ids' => false])));
        self::assertStringContainsString($id, $twig->render('chat/_message_id.html.twig', ['id' => $id, 'message_ids' => true]));
    }

    /**
     * The thread stops where the running turn started: what the turn stored shows in its Turn, not twice.
     */
    public function testARunningTurnShowsWhatItStoredAndThePartialAnswer(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $grep = new ToolCall('0', 'run_command', ['command' => 'grep', 'args' => ['-rn', 'brut', 'scratch']]);
        $round = Message::ofAssistant($grep);
        $round->getMetadata()->add(OpenRouterResultConverter::METADATA, ['cost' => 0.002, 'provider' => 'Alibaba', 'generation' => null]);
        $store->save(MessageBag::forId($conversation->getId(), ...[
            Message::ofUser('Premier tour'),
            Message::ofAssistant('Réponse 1'),
            Message::ofUser('Le brut ?'),
            $round,
            Message::ofToolCall($grep, 'b.txt:1:brut 100'),
        ]));
        $progress = self::getContainer()->get(TurnProgress::class);
        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000002', 'Le brut ?');
        $turns->claim('0193d1a0-0000-7000-8000-000000000002');
        $turns->begin('0193d1a0-0000-7000-8000-000000000002', 2);
        $progress->text('0193d1a0-0000-7000-8000-000000000002', 'Le brut est de');
        // A call of the current round, announced and not stored yet.
        $progress->toolAnnounced('0193d1a0-0000-7000-8000-000000000002', 'tool-live', new ToolCall('call_9', 'run_command', ['command' => 'grep -c brut scratch/b.txt']));
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        /** @return list<string> */
        $classes = static fn (Crawler $nodes): array => $nodes->each(static fn (Crawler $node): string => array_first(array_intersect(explode(' ', (string) $node->attr('class')), ['chat-user', 'chat-assistant', 'chat-tool'])) ?? '?');
        self::assertSame(['chat-user', 'chat-assistant'], $classes($crawler->filter('#thread > .chat-user, #thread > .chat-assistant')), 'The thread: the earlier turn only.');
        // Its hidden speech marker aside (speech_controller.js: a turn that ran on the page may be read without a click).
        self::assertSame(['chat-user', 'chat-assistant'], $classes($crawler->filter('#turn-0193d1a0-0000-7000-8000-000000000002 > :not([hidden])')), 'The turn: its stored question (once), then its bubble.');
        self::assertSame('0193d1a0-0000-7000-8000-000000000002', $crawler->filter('#turn-0193d1a0-0000-7000-8000-000000000002 > [hidden][data-controller="speech"]')->attr('data-speech-turn-value'));
        self::assertSame(['h2 You', 'h2 Ernest'], $crawler->filter('#turn-0193d1a0-0000-7000-8000-000000000002 .chat-msg > .chat-speaker:first-child')->each(static fn (Crawler $node): string => $node->nodeName().' '.$node->text()), 'A running turn says who speaks too.');
        $bubble = $crawler->filter('#turn-0193d1a0-0000-7000-8000-000000000002 > .chat-bubble');
        self::assertNotNull($bubble->filter('.chat-commands')->attr('open'), 'A running turn shows its command rows: the user follows the work.');
        self::assertCount(1, $bubble->filter('.chat-commands .chat-tool'));
        self::assertStringContainsString('Le brut est de', $bubble->filter('.chat-partial')->text(), 'The text being written ends the same bubble.');
        self::assertSame('grep -c brut scratch/b.txt', trim($bubble->filter('#tool-live .chat-tool-arguments pre')->text()), 'An announced call shows its command line too.');
        self::assertSame("Tokens not reported\n$0.0026", (string) $bubble->filter('.chat-turn-usage:last-child .chat-usage')->attr('data-bs-title'), 'What the turn cost so far (real price), at the foot of its bubble.');
        self::assertSame('turn-answer-0193d1a0-0000-7000-8000-000000000002', $bubble->filter('.chat-partial')->attr('id'), 'The text being written is its own component, re-rendered alone at each text tick.');

        // A text tick: the text being written re-renders alone, without the bubble nor the stored rounds.
        $progress->text('0193d1a0-0000-7000-8000-000000000002', 'Le brut est de 100.');
        $answer = $this->createLiveComponent('TurnAnswer', ['conversationId' => $conversation->getId()->toRfc4122(), 'turnId' => '0193d1a0-0000-7000-8000-000000000002', 'prefix' => 'writing-2'], $this->client)->refresh();
        $html = (string) $answer->response()->getContent();
        self::assertStringContainsString('Le brut est de 100.', $html);
        self::assertStringNotContainsString('chat-commands', $html, 'Nothing of the stored rounds travels with a tick.');
        self::assertStringNotContainsString('Premier tour', $html);

        // Between two rounds (roundSaved()), nothing is written: the component stays, hidden, for the next tick.
        $progress->roundSaved('0193d1a0-0000-7000-8000-000000000002');
        $empty = $this->createLiveComponent('TurnAnswer', ['conversationId' => $conversation->getId()->toRfc4122(), 'turnId' => '0193d1a0-0000-7000-8000-000000000002', 'prefix' => 'writing-2'], $this->client)->render()->crawler()->filter('.chat-partial');
        self::assertNotNull($empty->attr('hidden'));
        self::assertSame('', trim($empty->text()));
    }

    /**
     * The text being written belongs to the owner only, like the turn.
     */
    public function testTheTextBeingWrittenIsPrivate(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $progress = self::getContainer()->get(TurnProgress::class);
        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Secret ?');
        $turns->claim('0193d1a0-0000-7000-8000-000000000001');
        $turns->begin('0193d1a0-0000-7000-8000-000000000001', 0);
        $progress->text('0193d1a0-0000-7000-8000-000000000001', 'Le secret est');
        $paul = $this->user('paul@example.com');
        // Live props are signed: Paul replays Marie's component, rendered for her.
        $this->client->loginUser($owner);
        $answer = $this->createLiveComponent('TurnAnswer', ['conversationId' => $conversation->getId()->toRfc4122(), 'turnId' => '0193d1a0-0000-7000-8000-000000000001', 'prefix' => 'writing-0'], $this->client);
        $answer->render();
        $this->client->loginUser($paul);
        $this->client->catchExceptions(true);

        $answer->refresh();

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The composer's Stop button (Escape clicks it) shows only while a turn runs or waits. The running turn ends on the
     * worker's side, the composer says so.
     */
    public function testStopAsksTheRunningTurnToStop(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertCount(0, $crawler->filter('#message-form .composer-stop'), 'Idle: no Stop button.');

        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Compte les fichiers');
        $turns->claim('0193d1a0-0000-7000-8000-000000000001');
        $turns->begin('0193d1a0-0000-7000-8000-000000000001', 0);

        $view = $this->view($conversation);
        $stop = $view->render()->crawler()->filter('#message-form button.composer-stop[data-live-action-param="stop"]');
        self::assertCount(1, $stop, 'A turn runs: the Stop button, a LiveAction of the view.');
        self::assertSame('stop-shortcut', $stop->attr('data-controller'), 'Escape clicks it.');
        self::assertIcon('bi:stop-fill', $stop->filter('svg'));
        self::assertSame('Stop', $stop->filter('.visually-hidden')->text(), 'An icon button named by its hidden text.');
        self::assertSame('Stop (Esc)', $stop->attr('data-bs-title'), 'Rendered in English: loginUser() does not apply the account\'s language.');
        // assets/live/focus.js: gone once the turn stops, it hands its focus to the text area.
        self::assertSame('message_text_0', $stop->attr('data-focus-after-render'));
        self::assertCount(1, $view->render()->crawler()->filter('#message-form textarea#message_text_0'));

        $rendered = $view->call('stop')->render()->crawler();

        self::assertSame(TurnFailure::STOPPED, $turns->stopKind('0193d1a0-0000-7000-8000-000000000001'), 'The worker will stop the turn (TurnRunner).');
        self::assertCount(1, $rendered->filter('#turn-0193d1a0-0000-7000-8000-000000000001'), 'The running turn stays until the worker ends it.');
        self::assertSame('Stopping…', trim($rendered->filter('#message-form .composer-status')->text()), 'The composer says the turn is stopping.');
        self::assertCount(0, $rendered->filter('#message-form .composer-stop'), 'No second click.');
        self::assertNotNull($rendered->filter('#message-form .composer-send')->attr('disabled'), 'Still one turn at a time.');
    }

    /**
     * No worker took it yet: it ends at once, without a failure note, and the next message can be sent.
     */
    public function testStopEndsAQueuedTurnAtOnce(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Compte les fichiers');
        $view = $this->view($conversation);

        $rendered = $view->call('stop')->render()->crawler();

        self::assertSame(TurnStatus::Stopped, $turns->get('0193d1a0-0000-7000-8000-000000000001')?->getStatus(), 'Never to be taken by a worker.');
        self::assertCount(0, $rendered->filter('#turn-0193d1a0-0000-7000-8000-000000000001'));
        self::assertNull(self::getContainer()->get(TurnProgress::class)->lastFailure($conversation->getId()), 'Not a failure.');
        self::assertNull($rendered->filter('#message-form .composer-send')->attr('disabled'));
    }

    /**
     * The worker closed the stopped turn (FailedTurn, kind "stopped"): a quiet note, not an error.
     */
    public function testAStoppedTurnShowsAQuietNote(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $closing = Message::ofAssistant('[Note du harness : arrêté]');
        $closing->getMetadata()->add(\App\Chat\FailedTurn::METADATA_KEY, TurnFailure::STOPPED);
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Compte les fichiers'), $closing));
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertSame('Answer stopped.', trim($crawler->filter('#thread .chat-note')->text()));
        self::assertCount(0, $crawler->filter('#thread .text-danger-emphasis, #thread .text-warning-emphasis'));
        self::assertSame('Answer stopped.', $crawler->filter('#message-form .composer-status.visually-hidden[role="status"]')->text(), 'The composer\'s status says how the turn ended.');
    }

    public function testAFailedTurnShowsItsQuestionAndWhyUntilTheNextMessage(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $progress = self::getContainer()->get(TurnProgress::class);
        $turns = self::getContainer()->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Question perdue');
        $turns->claim('0193d1a0-0000-7000-8000-000000000001');
        $progress->finish('0193d1a0-0000-7000-8000-000000000001', TurnStatus::Failed, TurnFailure::FAILED);
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertStringContainsString('Question perdue', $crawler->filter('#thread .chat-user')->last()->text());
        self::assertCount(1, $crawler->filter('#thread .chat-assistant.text-danger-emphasis'));

        $this->view($conversation)->submitForm(['message' => ['text' => 'On réessaie']], 'send');
        $this->client->catchExceptions(true);
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertCount(0, $crawler->filter('#thread .text-danger-emphasis'), 'A new message closes the failure note.');
    }

    public function testTheContextGaugeRendersFromTheStoredHistory(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser(str_repeat('mot ', 400)), Message::ofAssistant('Réponse')));
        $this->client->loginUser($owner);

        // What the worker's signal triggers: a re-render of the component, from the store.
        $gauge = $this->createLiveComponent('ContextButton', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)->render()->crawler();

        self::assertStringContainsString('2 messages', $gauge->text());
        // The composer's button: a ring and the percentage, named in words, opening the panel
        // above it (a Bootstrap dropup that a click inside keeps open).
        $toggle = $gauge->filter('button#context-toggle[data-bs-toggle="dropdown"][data-bs-auto-close="outside"][aria-expanded="false"][aria-controls="context-panel"]');
        self::assertCount(1, $toggle);
        $percent = $toggle->filter('.context-percent')->text();
        self::assertMatchesRegularExpression('/^\d+%$/', $percent);
        self::assertSame('Context: '.$percent.' used', $toggle->attr('aria-label'));
        self::assertCount(1, $gauge->filter('.dropup > #context-panel.dropdown-menu'));
        self::assertCount(0, $gauge->filter('dl.composer-context-figures'), 'No paid call: no cost.');
        $bar = $gauge->filter('[role="progressbar"]');
        self::assertGreaterThan(0, (int) $bar->attr('aria-valuenow'), 'The stored history fills the gauge.');
        // Named by its visible label, its value said in tokens, not only as a percentage.
        self::assertSame('Context', $gauge->filter('#'.$bar->attr('aria-labelledby'))->text());
        self::assertMatchesRegularExpression('/^About [\d,]+ of [\d,]+ tokens \(\d+%\)$/', (string) $bar->attr('aria-valuetext'));
    }
}
