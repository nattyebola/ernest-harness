<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Attachment\Attachment;
use App\Attachment\Attachments;
use App\Chat\CurrentConversation;
use App\Chat\FailedTurn;
use App\Chat\Guard\EmptyAnswer;
use App\Chat\Guard\UngroundedAmounts;
use App\Chat\LivePublisher;
use App\Chat\MessageSender;
use App\Chat\ModelRoundLogger;
use App\Chat\OrphanTurnReaper;
use App\Chat\StopSignal;
use App\Chat\TranscriptBuilder;
use App\Chat\TurnCloser;
use App\Chat\TurnFailure;
use App\Chat\TurnHeartbeat;
use App\Chat\TurnMarker;
use App\Chat\TurnMetricsRecorder;
use App\Chat\TurnOutcome;
use App\Chat\TurnProgress;
use App\Chat\TurnQueue;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnRetry;
use App\Chat\TurnRunner;
use App\Chat\TurnStatus;
use App\Chat\TurnStopped;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\SharingSetting;
use App\Entity\TurnMetrics;
use App\Entity\User;
use App\Image\BankImages;
use App\Message\AgentTurn;
use App\Message\BankImagesRequested;
use App\MessageHandler\AgentTurnHandler;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\OpenRouter\OpenRouterBilling;
use App\Repository\BankImageRepository;
use App\Repository\ConversationRepository;
use App\Repository\TurnMetricsRepository;
use App\Repository\TurnRepository;
use App\SystemPrompt\SentSystemPrompt;
use App\Tests\Attachment\TestPhotos;
use App\Tests\Image\FakeWikimedia;
use App\Tests\Isolation\TestFiles;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The worker's side of a turn: it writes the turn's progress (TurnProgress) and signals the page through Mercure
 * (live_render, no HTML). What the page shows from them is tested with the Live Components (ConversationViewTest).
 */
final class AgentTurnHandlerTest extends KernelTestCase
{
    use UsesConnectors;

    /** @var list<Update> */
    private array $published = [];

    /** @var list<?string> text of 0193d1a0-0000-7000-8000-000000000001 in TurnProgress at each publication (null: no state) */
    private array $texts = [];

    /** The Mercure hub refuses every publication (php container restarting). */
    private bool $hubDown = false;

    private function hub(): MockHub
    {
        $progress = self::getContainer()->get(TurnProgress::class);

        return new MockHub('http://hub/.well-known/mercure', new StaticTokenProvider('jwt'), function (Update $update) use ($progress): string {
            if ($this->hubDown) {
                // What Hub::publish() throws when the php container (and its hub) restarts.
                throw new MercureRuntimeException('Failed to send an update.', 0, new TransportException('Connection refused for "http://php/.well-known/mercure".'));
            }
            $this->published[] = $update;
            $this->texts[] = $progress->state('0193d1a0-0000-7000-8000-000000000001')?->text;

            return 'id';
        });
    }

    private function handler(AgentInterface $agent, ?ModelAvailability $availability = null, ?WorkspaceScope $scope = null, ?LocaleSwitcher $localeSwitcher = null, string $agentName = 'ollama', ?CurrentConversation $current = null): AgentTurnHandler
    {
        $container = self::getContainer();
        $runner = new TurnRunner(
            $container->get('ai.message_store.doctrine.dbal.conversations'),
            $localeSwitcher ?? $container->get(LocaleSwitcher::class),
            new ModelRoundLogger(new NullLogger()),
            $container->get(OpenRouterBilling::class),
            $container->get(TurnMetricsRecorder::class),
            $container->get(ClockInterface::class),
            $container->get(ModelChoice::class),
            $container->get(SentSystemPrompt::class),
            $container->get(StopSignal::class),
            new NullLogger(),
            [
                EmptyAnswer::NAME => new EmptyAnswer($container->get(TranslatorInterface::class)),
                UngroundedAmounts::NAME => $container->get(UngroundedAmounts::class),
            ],
        );

        $live = new LivePublisher($this->hub(), new NullLogger());
        $queue = new TurnQueuePublisher($container->get(TurnQueue::class), $live);
        $turns = $container->get(TurnRepository::class);
        $progress = $container->get(TurnProgress::class);

        return new AgentTurnHandler(
            new ServiceLocator([$agentName => static fn (): AgentInterface => $agent]),
            $container->get(EntityManagerInterface::class),
            $live,
            $current ?? new CurrentConversation(),
            $scope ?? new WorkspaceScope(),
            $availability ?? $container->get(ModelAvailability::class),
            $container->get(ModelCatalog::class),
            $container->get('ai.message_store.doctrine.dbal.conversations'),
            new NullLogger(),
            $progress,
            $turns,
            new TurnCloser($container->get(EntityManagerInterface::class), $turns, $progress, $container->get(FailedTurn::class), $container->get(TurnMetricsRecorder::class), $live, $queue),
            $runner,
            $container->get(ClockInterface::class),
            $container->get(BankImages::class),
            $container->get(Attachments::class),
            $container->get(TurnHeartbeat::class),
            $queue,
        );
    }

    /**
     * What the site does when the message is sent (MessageSender::send()).
     *
     * @param list<string> $attachments
     */
    private function send(Conversation $conversation, string $text = 'Bonjour', array $attachments = []): AgentTurn
    {
        // A test that sends several messages reuses the turn id the hub watches: the ended row goes first.
        $container = self::getContainer();
        $previous = $container->get(TurnRepository::class)->get('0193d1a0-0000-7000-8000-000000000001');
        if (null !== $previous) {
            $container->get(EntityManagerInterface::class)->remove($previous);
            $container->get(EntityManagerInterface::class)->flush();
        }
        self::assertTrue($container->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', $text, attachments: $attachments));

        return new AgentTurn('0193d1a0-0000-7000-8000-000000000001');
    }

    private function turnStatus(string $turnId = '0193d1a0-0000-7000-8000-000000000001'): ?TurnStatus
    {
        return self::getContainer()->get(TurnRepository::class)->get($turnId)?->getStatus();
    }

    /**
     * @return list<list<string>> ids targeted by each publication
     */
    private function signals(): array
    {
        return array_map(static function (Update $update): array {
            self::assertSame(1, preg_match('/<turbo-stream action="live_render" targets="([^"]+)">\s*<template><\/template>\s*<\/turbo-stream>/', $update->getData(), $match), 'A signal, never HTML.');

            return array_map(static fn (string $id): string => ltrim(trim($id), '#'), explode(',', $match[1]));
        }, $this->published);
    }

    /**
     * The last text of the turn written to TurnProgress while it ran.
     */
    private function lastText(): string
    {
        $texts = array_values(array_filter($this->texts, static fn (?string $text): bool => null !== $text && '' !== $text));
        self::assertNotEmpty($texts);

        return end($texts);
    }

    /**
     * Photos of ```image blocks (docs/rendering.md): looked up at Wikimedia by the worker before the answer is
     * final, in the owner's language; Wikimedia unreachable leaves nothing recorded and the turn ends as usual.
     */
    public function testLooksUpThePhotosOfTheAnswerBeforeItIsFinal(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('photos@example.test');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Photos', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        MockOllama::$wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Tour Eiffel' => ['lead' => 'Tour Eiffel.jpg'], 'Okapi' => ['lead' => 'Okapi.jpg']]],
            files: ['Tour Eiffel.jpg' => FakeWikimedia::photo(), 'Okapi.jpg' => FakeWikimedia::photo()],
        );
        // MockAgent stores nothing: the answer is saved as the real agent's message store would.
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $answering = static fn (string $answer): MockAgent => new MockAgent(['Bonjour' => static function () use ($store, $conversation, $answer): StreamResult {
            $store->save($store->load($conversation->getId())->with(Message::ofUser('Bonjour'))->with(Message::ofAssistant($answer)));

            return new StreamResult((static function () use ($answer) {
                yield new TextDelta($answer);
            })());
        }]);
        $agent = $answering("La voici.\n\n```image\nsubject: Tour Eiffel\ncaption: Construite pour 1889\n```\n\nEt un `subject:` cité dans le texte.");

        $this->handler($agent)($this->send($conversation));

        $photos = $container->get(BankImageRepository::class)->ofSubject('tour eiffel', 'fr');
        self::assertNotNull($photos);
        self::assertSame('Tour Eiffel', $photos->getTitle());
        self::assertCount(1, $photos->getPhotos());
        self::assertNull($container->get(BankImageRepository::class)->ofSubject('Okapi', 'fr'), 'Only the subjects the answer shows.');

        // A second turn naming the same subject asks Wikimedia nothing.
        MockOllama::$wikimedia->requests = [];
        $entityManager->flush();
        $this->handler($agent)($this->send($conversation));
        self::assertSame([], MockOllama::$wikimedia->requests);

        // Unreachable: nothing recorded (looked up again next time), the turn ends as usual.
        MockOllama::$wikimedia = new FakeWikimedia();
        MockOllama::$wikimedia->down = true;
        $entityManager->flush();
        $this->handler($answering("```image\nsubject: Okapi\n```"))($this->send($conversation));
        self::assertNull($container->get(BankImageRepository::class)->ofSubject('Okapi', 'fr'));
        self::assertNull($container->get(TurnProgress::class)->lastFailure($conversation->getId()));
        // ...and queued, to be looked up again a minute later.
        $queued = array_values(array_filter(self::getQueuedMessages('background'), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof BankImagesRequested));
        self::assertCount(1, $queued);
        self::assertEquals(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Okapi']), $queued[0]->getMessage());
        self::assertSame(BankImagesRequested::DELAY_MS, $queued[0]->last(DelayStamp::class)?->getDelay());

        // Stopped after an answer was stored: that answer is shown as final, with its photos.
        MockOllama::$wikimedia = new FakeWikimedia(articles: ['fr' => ['Okapi' => ['lead' => 'Okapi.jpg']]], files: ['Okapi.jpg' => FakeWikimedia::photo()]);
        $entityManager->flush();
        $this->handler(new MockAgent(['Bonjour' => static function () use ($store, $conversation): StreamResult {
            $store->save($store->load($conversation->getId())->with(Message::ofUser('Bonjour'))->with(Message::ofAssistant("```image\nsubject: Okapi\n```")));

            return new StreamResult((static function () {
                yield new TextDelta('…');

                throw new TurnStopped();
            })());
        }]))($this->send($conversation));
        self::assertNotNull($container->get(BankImageRepository::class)->ofSubject('Okapi', 'fr'));
    }

    /**
     * The photos and PDFs joined to the question are described when the turn starts: type from the content, SHA-256
     * of the file as sent, a PDF's pages counted by pdfinfo in the conversation's jail.
     */
    public function testThePhotosAndPdfsOfTheQuestionAreDescribedInItsMetadata(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('pieces@example.test');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Cours', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        $scratch = $container->get(Workspace::class)->conversationDirectoryOf($owner, $conversation->getId());
        $photo = TestPhotos::jpeg(40, 20);
        $pdf = "%PDF-1.4\n%%EOF\n";
        new Filesystem()->dumpFile($scratch.'/cours.jpg', $photo);
        new Filesystem()->dumpFile($scratch.'/exercices.pdf', $pdf);
        new Filesystem()->dumpFile($scratch.'/notes.txt', 'Notes.');
        MockOllama::$bash = [json_encode(['exit_code' => 0, 'stdout' => "Producer: test\nPages:          3\n", 'stderr' => ''], \JSON_THROW_ON_ERROR)];
        $question = null;
        $agent = new MockAgent(['Explique' => static function (MessageBag $messages) use (&$question): StreamResult {
            $question = $messages->getUserMessage();

            return new StreamResult((static function () {
                yield new TextDelta('Voici.');
            })());
        }]);

        $this->handler($agent, scope: $container->get(WorkspaceScope::class))($this->send($conversation, 'Explique', ['scratch/cours.jpg', 'scratch/exercices.pdf', 'scratch/notes.txt', 'scratch/absent.jpg']));

        self::assertInstanceOf(UserMessage::class, $question);
        self::assertEquals([
            new Attachment('scratch/cours.jpg', 'image/jpeg', hash('sha256', $photo)),
            new Attachment('scratch/exercices.pdf', 'application/pdf', hash('sha256', $pdf), 3),
        ], Attachment::of($question), 'Neither a text file nor a file gone meanwhile.');
        $count = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/bash')));
        self::assertCount(1, $count);
        $body = json_decode($count[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame("pdfinfo -- 'scratch/exercices.pdf'", $body['command'] ?? null);
        self::assertFalse($body['session'] ?? null, 'The model\'s shell is left alone.');
    }

    public function testStreamsTheAnswerInTheOwnerLanguageOverMercure(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        $updatedBefore = $conversation->getUpdatedAt();

        $localeSwitcher = $container->get(LocaleSwitcher::class);
        $localeDuringCall = null;
        $scope = new WorkspaceScope();
        $workspace = new Workspace(TestFiles::directory().'/workspace', $scope);
        $workspaceDuringCall = null;
        // Fake agent: answers in two chunks of text, like a streaming model.
        $agent = new MockAgent(['Bonjour' => static function () use ($localeSwitcher, &$localeDuringCall, $workspace, &$workspaceDuringCall): StreamResult {
            $localeDuringCall = $localeSwitcher->getLocale();
            $workspaceDuringCall = [$workspace->root(), $workspace->workDirectory()];

            return new StreamResult((static function () {
                yield new TextDelta('Salut ');
                yield new TextDelta('Marie !');
            })());
        }]);

        $handler = $this->handler($agent, scope: $scope, localeSwitcher: $localeSwitcher);

        $localeBefore = $localeSwitcher->getLocale();
        $handler($this->send($conversation));

        self::assertSame('fr', $localeDuringCall, 'The turn runs in the owner\'s language.');
        self::assertSame($localeBefore, $localeSwitcher->getLocale(), 'The locale is restored after the turn.');
        self::assertSame([$workspace->directoryOf($owner), 'scratch'], $workspaceDuringCall, 'The tools work in the owner\'s folder, with the conversation\'s directory.');
        self::assertNull($scope->user(), 'The scope is cleared after the turn.');

        $signals = $this->signals();
        self::assertContains(['turn-0193d1a0-0000-7000-8000-000000000001', 'turn-answer-0193d1a0-0000-7000-8000-000000000001'], $signals, 'The first text of the model call shows the turn\'s bubble.');
        self::assertContains(['turn-answer-0193d1a0-0000-7000-8000-000000000001'], $signals, 'The text that follows re-renders the text being written only.');
        self::assertSame('Salut Marie !', $this->lastText(), 'The partial answer is written to the turn\'s progress.');
        foreach ($this->published as $update) {
            self::assertTrue($update->isPrivate(), 'No public publication.');
            self::assertSame(['https://harness.local/users/'.$owner->getId().'/conversations/'.$conversation->getId()->toRfc4122()], $update->getTopics());
        }
        self::assertSame(['conversation', 'files-button', 'file-manager', 'context-status', 'conversation-list'], end($signals), 'At the end, the page re-renders the thread, the files, the gauges and the list of conversations.');
        $progress = $container->get(TurnProgress::class);
        self::assertNull($progress->active($conversation->getId()), 'Finished: the turn leaves the page\'s active turns.');
        self::assertNull($progress->lastFailure($conversation->getId()));
        self::assertGreaterThanOrEqual($updatedBefore, $conversation->getUpdatedAt());
        self::assertSame(TurnStatus::Finished, $this->turnStatus(), 'Turn finished: no more waiting bubble on reload.');
    }

    /**
     * The hub lives in the php container; restarting it during a turn must not fail a turn already paid
     * for, nor skip the end of the turn (its row, the scope). The page catches up on reconnect.
     */
    public function testAnUnreachableMercureHubNeverFailsTheTurn(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        $agent = new MockAgent(['Bonjour' => static fn (): StreamResult => new StreamResult((static function () {
            yield new TextDelta('Salut ');
            yield new TextDelta('Marie !');
        })())]);
        $current = new CurrentConversation();
        $scope = new WorkspaceScope();
        $this->hubDown = true;

        $this->handler($agent, scope: $scope, current: $current)($this->send($conversation));

        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertSame([TurnOutcome::ANSWERED], array_map(static fn (TurnMetrics $row): string => $row->getOutcome(), $metrics), 'The turn ran to its answer.');
        $progress = $container->get(TurnProgress::class);
        self::assertNull($progress->active($conversation->getId()));
        self::assertNull($progress->lastFailure($conversation->getId()), 'No failure note: the turn succeeded.');
        self::assertSame(TurnStatus::Finished, $this->turnStatus());
        self::assertNull($current->get(), 'The current conversation is cleared.');
        self::assertNull($scope->user(), 'The scope is cleared.');
    }

    public function testATurnOnADisabledModelNeverReachesIt(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $connector = self::ollama();
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $connector);
        $entityManager->persist($conversation);
        $entityManager->flush();

        // Disabled between sending the message and its handling by the worker.
        $availability = $container->get(ModelAvailability::class);
        $availability->setEnabled($connector, false, 'admin@example.com');

        $called = false;
        $agent = new MockAgent(['Bonjour' => static function () use (&$called): string {
            $called = true;

            return 'Ne devrait pas répondre';
        }]);

        try {
            $this->handler($agent, $availability)($this->send($conversation));
        } finally {
            $availability->setEnabled($connector, true, 'admin@example.com');
        }

        self::assertFalse($called, 'The disabled model is never called (no reloading on the GPU).');
        self::assertSame([['turn-0193d1a0-0000-7000-8000-000000000001'], ['conversation']], $this->signals(), 'Taken off the queue, then the thread shows the note.');
        self::assertSame(TurnStatus::Failed, $this->turnStatus());
        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertSame([[TurnOutcome::FAILED, 0]], array_map(static fn (TurnMetrics $row): array => [$row->getOutcome(), $row->getModelCalls()], $metrics), 'A turn that never ran has its figures too.');
        $progress = $container->get(TurnProgress::class);
        self::assertNull($progress->active($conversation->getId()), 'No bubble spinning forever.');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $progress->lastFailure($conversation->getId()), 'The failure shows with its question.');
    }

    /**
     * Ollama stopped between sending and handling, the turn never reaches the model (no call failing on a connection
     * refused) and ends with its note, like on a connector turned off.
     */
    public function testATurnOnAStoppedOllamaNeverReachesIt(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        MockOllama::$ollamaDown = true;

        $called = false;
        $agent = new MockAgent(['Bonjour' => static function () use (&$called): string {
            $called = true;

            return 'Ne devrait pas répondre';
        }]);
        try {
            $this->handler($agent, $container->get(ModelAvailability::class))($this->send($conversation));
        } finally {
            // This class resets MockOllama in a few tests only.
            MockOllama::$ollamaDown = false;
        }

        self::assertFalse($called);
        self::assertSame(TurnStatus::Failed, $this->turnStatus());
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $container->get(TurnProgress::class)->lastFailure($conversation->getId()));
    }

    /**
     * The model loops and the HTTP client cuts the call off (max_duration): the turn fails cleanly.
     * The exception must bubble up: it is what moves the message to the "failed" transport (max_retries: 0).
     */
    public function testATimedOutModelFailsTheTurnAndFreesTheConversation(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        $agent = new MockAgent(['Bonjour' => static fn (): StreamResult => new StreamResult((static function () {
            yield new TextDelta('Les fleuves de France sont ');
            throw new TransportException('Operation timed out after 300000 milliseconds with 1234 bytes received');
        })())]);

        $handler = $this->handler($agent);

        try {
            $handler($this->send($conversation));
            self::fail('The timeout must bubble up to Messenger.');
        } catch (TransportException) {
        }

        self::assertSame(['conversation', 'files-button', 'file-manager', 'context-status', 'conversation-list'], array_last($this->signals()));
        $progress = $container->get(TurnProgress::class);
        self::assertNull($progress->active($conversation->getId()), 'The partial answer is gone: the turn is over.');
        // The fake agent stores nothing: the question would be lost, the failure note shows it.
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, 'Bonjour'), $progress->lastFailure($conversation->getId()));
        self::assertFalse($container->get(TurnRepository::class)->hasActiveIn($conversation), 'The conversation takes its next message.');
    }

    /**
     * The model's call fails after a tool round was saved. The history ends the turn with the harness's
     * note (the model will read it on the next turn), and the thread shows it instead of the TurnProgress note.
     * The question carries its turn id; the turn runs, its conversation busy, until the end.
     */
    public function testATurnThatFailsAfterAToolRoundIsClosedInTheHistory(): void
    {
        $container = self::getContainer();
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $turns = $container->get(TurnRepository::class);
        /** @var \ArrayObject<string, bool> $seen */
        $seen = new \ArrayObject();
        $agent = new readonly class($store, $turns, $seen) implements AgentInterface {
            /**
             * @param \ArrayObject<string, bool> $seen
             */
            public function __construct(private MessageStoreInterface $store, private TurnRepository $turns, private \ArrayObject $seen)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;
                $this->seen['running'] = TurnStatus::Running === $this->turns->get('0193d1a0-0000-7000-8000-000000000001')?->getStatus();

                return new Execution(static function () use ($input, $store): \Generator {
                    $store->save($input);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $toolCall = new ToolCall('call-1', 'run_command', ['command' => 'ls scratch']);
                    $store->save($input->with(Message::ofAssistant($toolCall))->with(Message::ofToolCall($toolCall, 'a.txt')));
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');

                    throw new TransportException('Operation timed out after 300000 milliseconds');
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        try {
            $this->runTurnWith($agent);
            self::fail('The failure must bubble up to Messenger.');
        } catch (TransportException) {
        }

        $conversation = $container->get(ConversationRepository::class)->findAll()[0];
        $messages = $store->load($conversation->getId())->getMessages();
        self::assertCount(4, $messages, 'Question, tool round, closing note.');
        self::assertSame('0193d1a0-0000-7000-8000-000000000001', TurnMarker::of($messages[0]), 'The question carries its turn.');
        self::assertSame(TurnFailure::FAILED, FailedTurn::kindOf($messages[3]));
        self::assertInstanceOf(AssistantMessage::class, $messages[3]);
        self::assertStringStartsWith('[Note du harness', $messages[3]->asText() ?? '', 'In the owner\'s language.');
        self::assertNull($container->get(TurnProgress::class)->lastFailure($conversation->getId()), 'The thread shows the stored note: no second one.');
        self::assertSame(['user', 'tool', 'failure'], array_map(static fn ($entry): string => $entry->kind, $container->get(TranscriptBuilder::class)->build($conversation)));

        self::assertTrue($seen['running'] ?? null, 'Running while the model is called.');
        self::assertSame(TurnStatus::Failed, $this->turnStatus());
    }

    /**
     * The user stops the turn after a tool round. The worker cancels it before the next model call, closes
     * it in the history with a "stopped" note (no error for Messenger) and frees the conversation.
     */
    public function testAStoppedTurnEndsBeforeItsNextModelCallWithANote(): void
    {
        $container = self::getContainer();
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $progress = $container->get(TurnProgress::class);
        /** @var \ArrayObject<string, bool> $seen */
        $seen = new \ArrayObject();
        $agent = new readonly class($store, $container->get(TurnRepository::class), $seen) implements AgentInterface {
            /**
             * @param \ArrayObject<string, bool> $seen
             */
            public function __construct(private MessageStoreInterface $store, private TurnRepository $turns, private \ArrayObject $seen)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;
                $turns = $this->turns;
                $seen = $this->seen;

                return new Execution(static function () use ($input, $store, $turns, $seen): \Generator {
                    $store->save($input);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $toolCall = new ToolCall('call-1', 'run_command', ['command' => 'ls scratch']);
                    $store->save($input->with(Message::ofAssistant($toolCall))->with(Message::ofToolCall($toolCall, 'a.txt')));
                    // The user clicks Stop while the command runs.
                    $turns->requestStop('0193d1a0-0000-7000-8000-000000000001', TurnFailure::STOPPED);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $seen['secondCall'] = true;
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Trop tard'));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $conversation = $this->runTurnWith($agent);

        self::assertArrayNotHasKey('secondCall', $seen->getArrayCopy(), 'Cancelled as soon as the model call starts.');
        $messages = $store->load($conversation->getId())->getMessages();
        self::assertCount(4, $messages, 'Question, tool round, closing note; the text being written is dropped.');
        self::assertSame(TurnFailure::STOPPED, FailedTurn::kindOf($messages[3]));
        self::assertInstanceOf(AssistantMessage::class, $messages[3]);
        self::assertStringStartsWith('[Note du harness', $messages[3]->asText() ?? '', 'The model reads it on the next turn.');
        self::assertNull($progress->active($conversation->getId()));
        self::assertNull($progress->lastFailure($conversation->getId()), 'The thread shows the stored note.');
        self::assertSame(TurnStatus::Stopped, $this->turnStatus());
        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertSame([TurnOutcome::STOPPED], array_map(static fn (TurnMetrics $row): string => $row->getOutcome(), $metrics));
    }

    /**
     * A worker frozen for longer than TurnHeartbeat::SILENCE, then alive again: OrphanTurnReaper has written its
     * verdict meanwhile. The worker stops before its next model call instead of spending on a turn already over.
     */
    public function testAWorkerTakenForDeadStopsBeforeItsNextModelCall(): void
    {
        $container = self::getContainer();
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $turns = $container->get(TurnRepository::class);
        /** @var \ArrayObject<string, bool> $seen */
        $seen = new \ArrayObject();
        $agent = new readonly class($store, $turns, $seen) implements AgentInterface {
            /**
             * @param \ArrayObject<string, bool> $seen
             */
            public function __construct(private MessageStoreInterface $store, private TurnRepository $turns, private \ArrayObject $seen)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;
                $turns = $this->turns;
                $seen = $this->seen;

                return new Execution(static function () use ($input, $store, $turns, $seen): \Generator {
                    $store->save($input);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $toolCall = new ToolCall('call-1', 'run_command', ['command' => 'ls scratch']);
                    $store->save($input->with(Message::ofAssistant($toolCall))->with(Message::ofToolCall($toolCall, 'a.txt')));
                    // The worker freezes while the command runs; the reaper takes its turn for an orphan.
                    $turns->finish('0193d1a0-0000-7000-8000-000000000001', TurnStatus::Failed, TurnFailure::FAILED);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $seen['secondCall'] = true;
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Trop tard'));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $conversation = $this->runTurnWith($agent);

        self::assertArrayNotHasKey('secondCall', $seen->getArrayCopy(), 'Cancelled as soon as the model call starts.');
        self::assertSame(TurnStatus::Failed, $this->turnStatus(), 'The reaper\'s verdict stays.');
        self::assertEquals(new TurnFailure(TurnFailure::FAILED, null), $container->get(TurnProgress::class)->lastFailure($conversation->getId()));
    }

    /**
     * One worker, restarted mid-turn: the conversation's next message comes before the reaper's next run. It is not
     * refused: the orphan is closed in the history first, never left open under the next turn.
     */
    public function testTheNextMessageClosesTheConversationsOrphanFirst(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        // The orphan: started, a tool round stored, then its worker died two minutes ago.
        $orphan = '0193d1a0-0000-7000-8000-000000000009';
        $turns = $container->get(TurnRepository::class);
        $turns->add($conversation, $orphan, 'Liste mes fichiers');
        self::assertTrue($turns->claim($orphan));
        $turns->begin($orphan, 0);
        $container->get(Connection::class)->executeStatement('UPDATE turn SET heartbeat_at = ? WHERE id = ?', [new \DateTimeImmutable('-120 seconds'), $orphan], ['datetimetz_immutable', 'guid']);
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls scratch']);
        $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Liste mes fichiers'), Message::ofAssistant($ls), Message::ofToolCall($ls, 'a.txt')));
        /** @var \ArrayObject<string, ?string> $seen */
        $seen = new \ArrayObject();
        $agent = new readonly class($store, $seen) implements AgentInterface {
            /**
             * @param \ArrayObject<string, ?string> $seen
             */
            public function __construct(private MessageStoreInterface $store, private \ArrayObject $seen)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $last = array_last($this->store->load($input->getId())->getMessages());
                // The history the model would read, right before the new question.
                $this->seen['last'] = null === $last ? null : FailedTurn::kindOf($last);

                return new Execution(static function (): \Generator {
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Bonjour Marie'));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $sender = $container->get(MessageSender::class);
        self::assertNull($sender->refusal($owner, $conversation->getConnector(), $conversation), 'A dead worker does not hold the conversation.');
        $sender->send($conversation, 'Bonjour');
        $queued = self::getQueuedMessages('async')[0]->getMessage();
        self::assertInstanceOf(AgentTurn::class, $queued);
        $this->handler($agent)($queued);

        self::assertSame(TurnFailure::FAILED, $seen['last'] ?? null, 'Closed before the next question.');
        self::assertSame(TurnStatus::Failed, $this->turnStatus($orphan));
        self::assertSame(TurnStatus::Finished, $this->turnStatus($queued->turnId));
    }

    /**
     * A worker frozen for longer than TurnHeartbeat::SILENCE comes back while the conversation's next turn runs in
     * another worker, and its model call fails: it neither ends nor closes anything, the history is the next turn's.
     */
    public function testAWorkerTakenForDeadLeavesTheNextTurnsHistoryAlone(): void
    {
        $container = self::getContainer();
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $turns = $container->get(TurnRepository::class);
        $next = '0193d1a0-0000-7000-8000-000000000002';
        $agent = new MockAgent(['Bonjour' => static function () use ($container, $store, $turns, $next): StreamResult {
            $conversation = $turns->get('0193d1a0-0000-7000-8000-000000000001')?->getConversation();
            self::assertNotNull($conversation);
            $store->save(MessageBag::forId($conversation->getId(), Message::ofUser('Bonjour')));
            $container->get(Connection::class)->executeStatement("UPDATE turn SET heartbeat_at = NOW() - INTERVAL '2 minutes' WHERE id = ?", ['0193d1a0-0000-7000-8000-000000000001']);
            self::assertSame(1, $container->get(OrphanTurnReaper::class)->reapSilent($conversation));
            self::assertTrue($turns->add($conversation, $next, 'Et ensuite ?'), 'Free again.');
            self::assertTrue($turns->claim($next));
            $turns->begin($next, 2);
            $store->save($store->load($conversation->getId())->with(Message::ofUser('Et ensuite ?')));

            throw new TransportException('Operation timed out');
        }]);

        try {
            $this->runTurnWith($agent);
            self::fail('The failure must bubble up to Messenger.');
        } catch (TransportException) {
        }

        $conversation = $container->get(ConversationRepository::class)->findAll()[0];
        $messages = $store->load($conversation->getId())->getMessages();
        self::assertCount(3, $messages);
        self::assertSame(TurnFailure::FAILED, FailedTurn::kindOf($messages[1]), 'The reaper closed the first turn.');
        self::assertInstanceOf(UserMessage::class, $messages[2], 'Nothing written after the next turn\'s question.');
        self::assertSame(TurnStatus::Running, $this->turnStatus($next));
    }

    /**
     * Stop asked right as the worker took the turn (TurnStopper could no longer end it from the queue): the worker
     * ends it as stopped and never calls the model. A turn stopped earlier is never taken (TurnQueueTest).
     */
    public function testATurnStoppedAsTheWorkerTakesItNeverReachesTheModel(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        $called = false;
        $agent = new MockAgent(['Bonjour' => static function () use (&$called): string {
            $called = true;

            return 'Ne doit pas répondre';
        }]);
        $turn = $this->send($conversation);
        $progress = $container->get(TurnProgress::class);
        $container->get(TurnRepository::class)->requestStop('0193d1a0-0000-7000-8000-000000000001', TurnFailure::STOPPED);

        $this->handler($agent)($turn);

        self::assertFalse($called);
        self::assertNull($progress->active($conversation->getId()));
        self::assertNull($progress->lastFailure($conversation->getId()), 'Not a failure: the user asked for it.');
        self::assertSame([['turn-0193d1a0-0000-7000-8000-000000000001'], ['conversation']], $this->signals());
        self::assertSame(TurnStatus::Stopped, $this->turnStatus());
        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertSame([[TurnOutcome::STOPPED, 0]], array_map(static fn (TurnMetrics $row): array => [$row->getOutcome(), $row->getModelCalls()], $metrics));
    }

    /**
     * An admin turns the conversation's connector off while the turn runs a command. The worker cancels the
     * turn before its next model call, closes it with a "model off" note (not "stopped": the user asked for nothing),
     * and records the outcome as such.
     */
    public function testATurnWhoseConnectorIsTurnedOffEndsBeforeItsNextModelCallWithANote(): void
    {
        $container = self::getContainer();
        $store = $container->get('ai.message_store.doctrine.dbal.conversations');
        $availability = $container->get(ModelAvailability::class);
        $connector = self::ollama();
        /** @var \ArrayObject<string, bool> $seen */
        $seen = new \ArrayObject();
        $agent = new readonly class($store, $availability, $connector, $seen) implements AgentInterface {
            /**
             * @param \ArrayObject<string, bool> $seen
             */
            public function __construct(private MessageStoreInterface $store, private ModelAvailability $availability, private string $connector, private \ArrayObject $seen)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;
                $availability = $this->availability;
                $connector = $this->connector;
                $seen = $this->seen;

                return new Execution(static function () use ($input, $store, $availability, $connector, $seen): \Generator {
                    $store->save($input);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $toolCall = new ToolCall('call-1', 'run_command', ['command' => 'ls scratch']);
                    $store->save($input->with(Message::ofAssistant($toolCall))->with(Message::ofToolCall($toolCall, 'a.txt')));
                    // An admin turns the connector off while the command runs (section "Connectors" or the API).
                    $availability->setEnabled($connector, false, 'admin@example.com');
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');
                    $seen['secondCall'] = true;
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Trop tard'));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $conversation = $this->runTurnWith($agent, $connector);

        self::assertArrayNotHasKey('secondCall', $seen->getArrayCopy(), 'Cancelled as soon as the model call starts.');
        $messages = $store->load($conversation->getId())->getMessages();
        self::assertCount(4, $messages, 'Question, tool round, closing note.');
        self::assertSame(TurnFailure::MODEL_OFF, FailedTurn::kindOf($messages[3]));
        self::assertInstanceOf(AssistantMessage::class, $messages[3]);
        self::assertStringContainsString('administrateur', $messages[3]->asText() ?? '', 'The model reads why on the next turn, in the owner\'s language.');
        self::assertSame(['user', 'tool', 'failure'], array_map(static fn ($entry): string => $entry->kind, $container->get(TranscriptBuilder::class)->build($conversation)));
        self::assertSame(TurnStatus::Stopped, $this->turnStatus());
        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertSame([TurnOutcome::MODEL_OFF], array_map(static fn (TurnMetrics $row): string => $row->getOutcome(), $metrics));
    }

    /**
     * A turn queued on a connector the admin turns off leaves the page at once, its question kept above a
     * "model off" note; the worker then skips it without replacing that note. Turns on other connectors go on.
     */
    public function testAQueuedTurnWhoseConnectorIsTurnedOffLeavesThePageWithANote(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $progress = $container->get(TurnProgress::class);
        $turns = $container->get(TurnRepository::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $connector = self::ollama();
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $connector);
        $entityManager->persist($conversation);
        $other = new Conversation(Uuid::v7(), $owner, 'Salut', self::openRouter());
        $entityManager->persist($other);
        $entityManager->flush();
        $turn = $this->send($conversation);
        $turns->add($other, '0193d1a0-0000-7000-8000-000000000002', 'Salut');

        $container->get(ModelAvailability::class)->setEnabled($connector, false, 'admin@example.com');

        self::assertNull($progress->active($conversation->getId()));
        $failure = $progress->lastFailure($conversation->getId());
        self::assertSame(TurnFailure::MODEL_OFF, $failure?->kind);
        self::assertSame('Bonjour', $failure->question, 'The question is shown above the note: it was never stored.');
        self::assertSame(TurnStatus::Stopped, $this->turnStatus());
        self::assertSame('0193d1a0-0000-7000-8000-000000000002', $progress->active($other->getId())?->turnId, 'Another connector\'s turns go on.');
        self::assertNull($turns->stopKind('0193d1a0-0000-7000-8000-000000000002'));

        $called = false;
        $agent = new MockAgent(['Bonjour' => static function () use (&$called): string {
            $called = true;

            return 'Ne doit pas répondre';
        }]);
        $this->handler($agent)($turn);

        self::assertFalse($called);
        self::assertSame(TurnFailure::MODEL_OFF, $progress->lastFailure($conversation->getId())?->kind, 'Not replaced by "failed".');
    }

    /**
     * Another worker took the turn (two workers, or Messenger handing the message out again after redeliver_timeout).
     */
    public function testATurnAlreadyTakenIsNeverRunTwice(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        $turn = $this->send($conversation);
        self::assertTrue($container->get(TurnRepository::class)->claim($turn->turnId));

        $agent = new MockAgent(['Bonjour' => 'Ne doit pas répondre']);
        $this->handler($agent)($turn);

        self::assertSame(0, $agent->getCallCount(), 'Never sent twice to the model.');
        self::assertSame([], $this->published);
        self::assertSame(TurnStatus::Running, $this->turnStatus(), 'The other worker ends it.');
    }

    /**
     * @param list<string> $answers what the model "answers" on each call, in order ('': thinking only)
     *
     * @return array{MockAgent, Conversation}
     */
    private function runTurnAnswering(array $answers): array
    {
        $reply = static function () use (&$answers): StreamResult {
            $text = array_shift($answers) ?? 'trop d\'appels';

            return new StreamResult((static function () use ($text) {
                if ('' !== $text) {
                    yield new TextDelta($text);
                }
            })());
        };
        $retryPrompt = self::getContainer()->get(TranslatorInterface::class)->trans('agent.retry.empty_answer', domain: 'prompts', locale: 'fr');
        $agent = new MockAgent(['Bonjour' => $reply, $retryPrompt => $reply]);

        return [$agent, $this->runTurnWith($agent)];
    }

    /**
     * A "Bonjour" turn from Marie (fr), handled by the handler with this fake agent.
     */
    private function runTurnWith(AgentInterface $agent, ?string $connector = null): Conversation
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $connector ?? self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        $this->handler($agent)($this->send($conversation));

        return $conversation;
    }

    /**
     * Two model calls separated by a large tool result, like Agent::call: the history is saved
     * before each call. The gauge must move during the turn, not only at the end.
     */
    public function testTheContextGaugeIsSignalledBeforeEachModelCall(): void
    {
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $agent = new readonly class($store) implements AgentInterface {
            public function __construct(private MessageStoreInterface $store)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;

                return new Execution(static function () use ($input, $store): \Generator {
                    $store->save($input);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');

                    $toolCall = new ToolCall('call-1', 'run_command', ['command' => 'cat', 'args' => ['gros.txt']]);
                    $round = $input->with(Message::ofAssistant($toolCall))->with(Message::ofToolCall($toolCall, str_repeat('ligne de résultat ', 500)));
                    $store->save($round);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen3:14b');

                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Fini.'));
                    $final = new TextResult('Fini.');
                    yield new ResultUpdate($final, static fn (): MessageBag => $round->with(Message::ofAssistant('Fini.')));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $this->runTurnWith($agent);

        $contextSignals = array_keys(array_filter($this->signals(), static fn (array $targets): bool => \in_array('context-status', $targets, true)));
        self::assertCount(3, $contextSignals, 'One signal before each model call (the history was just saved), then one at the end of the turn.');
        $answered = array_key_first(array_filter($this->texts, static fn (?string $text): bool => 'Fini.' === $text));
        self::assertNotNull($answered);
        self::assertLessThan($answered, $contextSignals[1], 'The gauge moves before the answer, not only after.');
    }

    public function testAnEmptyAnswerIsRetriedOnceWithAMarkedMessage(): void
    {
        [$agent] = $this->runTurnAnswering(['', 'Voici les montants.']);

        self::assertSame(2, $agent->getCallCount(), 'A single retry.');
        $retry = $agent->getCall(1)['messages']->getUserMessage();
        self::assertNotNull($retry);
        self::assertStringContainsString('Continue la tâche', (string) $retry->asText(), 'Retry prompt in the owner\'s language.');
        self::assertSame(EmptyAnswer::NAME, TurnRetry::guardOf($retry), 'Flagged: the thread shows it as a note, not as a user message.');
        self::assertSame('Voici les montants.', $this->lastText());
    }

    public function testStillEmptyAfterTheRetryTheTurnEndsWithoutLooping(): void
    {
        [$agent, $conversation] = $this->runTurnAnswering(['', '']);

        self::assertSame(2, $agent->getCallCount(), 'No retry loop.');
        // Not a failure: the stored empty answer shows as a note in the thread (EmptyAnswer, TranscriptBuilder).
        self::assertNull(self::getContainer()->get(TurnProgress::class)->lastFailure($conversation->getId()));
        self::assertSame(TurnStatus::Finished, $this->turnStatus(), 'The turn is over.');
    }

    public function testAnAnswerIsNeverRetried(): void
    {
        [$agent] = $this->runTurnAnswering(['Salut !']);

        self::assertSame(1, $agent->getCallCount());
    }

    public function testAFullContextEndsTheTurnWithAnExplanationNotAFailure(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        // What Ollama returns with truncate:false (OllamaStrictContextClient), as symfony/ai surfaces it.
        $agent = new MockAgent(['Bonjour' => static fn (): StreamResult => new StreamResult((static function () {
            yield from [];
            throw new BadRequestException('Bad Request: request (17227 tokens) exceeds the available context size (16384 tokens), try increasing it');
        })())]);

        $this->handler($agent)($this->send($conversation));

        // No exception: replaying the turn would change nothing.
        self::assertEquals(new TurnFailure(TurnFailure::CONTEXT_FULL, 'Bonjour'), $container->get(TurnProgress::class)->lastFailure($conversation->getId()));
        self::assertSame(TurnStatus::Failed, $this->turnStatus());
    }

    /**
     * The real OpenRouter agent, its account's share of the month already used: SharingGuard refuses the first model
     * call before it is sent, and the turn ends with a note in the history, not as a failure (no retry, no exception).
     */
    public function testASpentShareStopsTheTurnBeforeTheModelIsCalled(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        MockOllama::reset();

        $owner = new User();
        $owner->setEmail('lea@example.test');
        $owner->setLocale('fr');
        $connector = self::openRouter();
        $owner->setModelAccess([$connector => true]);
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $entityManager->persist(new SharingSetting(1000, 500, 10.0, new \DateTimeImmutable(), 'admin@example.test'));
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $connector);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.001, $owner->getId(), promptTokens: 1000, completionTokens: 0));
        $entityManager->flush();
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('Jamais envoyé', 0.001)];

        $this->handler($container->get('ai.agent.open_router'), agentName: 'open_router', current: $container->get(CurrentConversation::class))($this->send($conversation));

        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')), 'Nothing was sent to OpenRouter.');
        $messages = $container->get('ai.message_store.doctrine.dbal.conversations')->load($conversation->getId())->getMessages();
        $last = end($messages);
        self::assertInstanceOf(AssistantMessage::class, $last);
        self::assertSame(TurnFailure::SHARE_SPENT, FailedTurn::kindOf($last), 'The history closes the turn with a note.');
        self::assertSame(TurnStatus::Failed, $this->turnStatus());
        self::assertContains(LivePublisher::CONTEXT, array_merge(...$this->signals()), 'The composer\'s "Context" (its share) is refreshed at the end of the turn.');
        $metrics = $container->get(TurnMetricsRepository::class)->findBy(['conversationId' => $conversation->getId()]);
        self::assertCount(1, $metrics, 'The stopped turn has its figures too.');
        self::assertSame([TurnOutcome::SHARE_SPENT, $owner->getId(), '0193d1a0-0000-7000-8000-000000000001', 0], [$metrics[0]->getOutcome(), $metrics[0]->getUserId(), $metrics[0]->getTurnId(), $metrics[0]->getModelCalls()], 'The worker\'s account and turn; no model call was made.');
    }

    /**
     * A real case: the model copies the amounts from a grep and adds them up in its head. The harness sees
     * amounts that no tool displayed and retries once, with a note in the thread.
     */
    public function testAnswerWithAmountsWorkedOutByHandIsCheckedOnce(): void
    {
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $agent = new class($store) implements AgentInterface {
            /** @var list<MessageBag> */
            public array $inputs = [];

            public function __construct(private readonly MessageStoreInterface $store)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $this->inputs[] = $input;
                $first = 1 === \count($this->inputs);
                $store = $this->store;

                return new Execution(static function () use ($input, $store, $first): \Generator {
                    // Like Agent::call: the stored history, followed by the new message, saved at each step.
                    $bag = $store->load($input->getId())->merge($input);
                    $store->save($bag);
                    if ($first) {
                        $grep = new ToolCall('0', 'run_command', ['command' => "grep -rn 'Salaire brut' scratch/b"]);
                        $bag = $bag->with(Message::ofAssistant($grep))->with(Message::ofToolCall($grep, "scratch/b/01.txt:8:Salaire brut     3 495.62\nscratch/b/02.txt:8:Salaire brut     4 211.07"));
                        $store->save($bag);
                        $text = 'Total de tête : 9 248,03 €.';
                    } else {
                        $awk = new ToolCall('0', 'run_command', ['command' => 'awk \'/Salaire brut/ { gsub(/ /, ""); s += substr($0, index($0, "t") + 1) } END { printf "%.2f", s }\' scratch/b/*']);
                        $bag = $bag->with(Message::ofAssistant($awk))->with(Message::ofToolCall($awk, '7706.69'));
                        $store->save($bag);
                        $text = 'Total calculé par awk : 7 706,69 €.';
                    }
                    $final = $bag->with(Message::ofAssistant($text));
                    $store->save($final);
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta($text));
                    yield new ResultUpdate(new TextResult($text), static fn (): MessageBag => $final);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $conversation = $this->runTurnWith($agent);

        self::assertCount(2, $agent->inputs, 'A single retry.');
        $retry = $agent->inputs[1]->getUserMessage();
        self::assertNotNull($retry);
        self::assertSame(UngroundedAmounts::NAME, TurnRetry::guardOf($retry), 'Flagged: a note in the thread, not a user message.');
        self::assertStringContainsString('9 248,03', (string) $retry->asText(), 'The retry prompt quotes the amounts computed mentally.');
        self::assertStringContainsString('awk', (string) $retry->asText());
        self::assertSame('Total calculé par awk : 7 706,69 €.', $this->lastText());

        $kinds = array_map(static fn ($entry): string => $entry->kind, self::getContainer()->get(TranscriptBuilder::class)->build($conversation));
        self::assertSame(['user', 'tool', 'assistant', 'guard', 'tool', 'assistant'], $kinds, 'On reload: the mental-arithmetic answer, the note, then the verified answer.');
    }
}
