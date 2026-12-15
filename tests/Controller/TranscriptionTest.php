<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnMarker;
use App\Chat\TurnProgress;
use App\Chat\TurnStatus;
use App\Controller\TranscriptionController;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\VoiceConnectors;
use App\OpenRouter\OpenRouterAudioClient;
use App\Repository\ModelCallRepository;
use App\Repository\TurnRepository;
use App\Tests\AssertsIcons;
use App\Tests\CapturesLiveSignals;
use App\Tests\Isolation\TestFiles;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Voice\SpeechAutoplay;
use App\Voice\TranscriptionAction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * A question spoken into the microphone: the composer's microphone sends the
 * audio to chat_transcription, which answers its text (hesitations removed); its exact cost goes on the account's
 * share at once, in tokens at the input price of the conversation's model, and under the bubble of the turn the text
 * was sent with.
 */
final class TranscriptionTest extends WebTestCase
{
    use AssertsIcons;
    use CapturesLiveSignals;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    /** What the harness keeps of MockOllama::TRANSCRIPTION_TEXT. */
    private const string TEXT = 'Combien font trois fois quatre ?';
    /** Qwen4 Max's input price at Alibaba, the pinned provider (MockOllama), per token. */
    private const float INPUT_PRICE = 0.000001425;

    private KernelBrowser $client;
    private string $paid;
    private string $audio;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        $this->paid = self::openRouter();
        // A few bytes standing for a recording: a WebM (EBML) header.
        $this->audio = TestFiles::directory().'/harness-question.webm';
        new Filesystem()->dumpFile($this->audio, "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01synthetic-opus");
    }

    private function owner(bool $paid = true, string $email = 'marie@example.test'): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setModelAccess([$this->paid => $paid]);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    private function conversationOf(User $owner): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, 'Calcul', $this->paid);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        return $conversation;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    private function speak(array $fields, array $headers = ['HTTP_X_MICROPHONE' => '1'], string $type = 'audio/webm'): mixed
    {
        $this->client->request('POST', '/transcription', $fields, ['audio' => new UploadedFile($this->audio, 'question.webm', $type, test: true)], $headers);

        return json_decode($this->client->getInternalResponse()->getContent(), true);
    }

    /**
     * @return list<array<string, mixed>> the bodies of the transcription calls sent to OpenRouter
     */
    private function transcriptionCalls(): array
    {
        $calls = array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/audio/transcriptions'));

        /** @var list<array<string, mixed>> $bodies */
        $bodies = array_values(array_map(static fn (array $request): array => (array) json_decode($request['body'], true, flags: \JSON_THROW_ON_ERROR), $calls));

        return $bodies;
    }

    private function call(?int $id = null): ModelCall
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $calls = $entityManager->getRepository(ModelCall::class);
        $call = null === $id ? $calls->findOneBy(['kind' => ModelCallKind::Transcription]) : $calls->find($id);
        self::assertInstanceOf(ModelCall::class, $call);

        return $call;
    }

    public function testASpokenQuestionComesBackAsTextWithItsCostOnTheShare(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $answer = $this->speak(['conversation' => $conversation->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        self::assertIsArray($answer);
        self::assertSame(self::TEXT, $answer['text'], 'The hesitation is gone.');
        $calls = $this->transcriptionCalls();
        self::assertCount(1, $calls);
        $audio = $calls[0]['input_audio'] ?? null;
        self::assertIsArray($audio);
        self::assertSame(
            ['mistralai/voxtral-mini-transcribe-3-0', 'webm', base64_encode(new Filesystem()->readFile($this->audio)), 'en', ['only' => ['mistral/eu'], 'allow_fallbacks' => false]],
            // The account's language (English by default).
            [$calls[0]['model'], $audio['format'] ?? null, $audio['data'] ?? null, $calls[0]['language'], $calls[0]['provider']],
        );

        $call = $this->call();
        self::assertSame($call->getId(), $answer['call']);
        self::assertSame(
            [$owner->getId(), $conversation->getId()->toRfc4122(), null, false, MockOllama::TRANSCRIPTION_COST],
            [$call->getUserId(), $call->getConversationId()?->toRfc4122(), $call->getTurnId(), $call->isEstimated(), $call->getCost()],
            'The exact cost, at once; no turn until the text is sent.',
        );
        self::assertSame((int) round(MockOllama::TRANSCRIPTION_COST / self::INPUT_PRICE), $call->getPromptTokens(), 'In tokens at the input price of the conversation\'s model.');
        self::assertNull($call->getCompletionTokens());
    }

    /**
     * PHP cuts a web request at 30 s; openrouter.client allows 300 s for the worker's answers.
     */
    public function testTheCallEndsBeforePhpCutsTheRequest(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);

        $this->speak(['conversation' => $this->conversationOf($owner)->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        $calls = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/audio/transcriptions')));
        self::assertSame([[OpenRouterAudioClient::MAX_DURATION, OpenRouterAudioClient::IDLE_TIMEOUT]], array_map(static fn (array $request): array => [$request['max_duration'], $request['timeout']], $calls));
    }

    public function testTheSessionIsReleasedBeforeTheCallSoTheOtherRequestsOfThePageAreNotHeld(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);
        $sessionOpen = [];
        MockOllama::$onRequest = static function (string $method, string $url) use (&$sessionOpen): void {
            if (str_ends_with($url, '/api/v1/audio/transcriptions')) {
                $sessionOpen[] = self::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class)->getSession()->isStarted();
            }
        };

        $this->speak(['conversation' => $this->conversationOf($owner)->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        self::assertSame([false], $sessionOpen, 'PHP keeps the session file locked while it is open.');
    }

    public function testBeforeTheConversationExistsItIsPricedAtTheChosenModel(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);

        $answer = $this->speak(['connector' => $this->paid]);

        self::assertResponseIsSuccessful();
        self::assertIsArray($answer);
        $call = $this->call();
        self::assertSame([$owner->getId(), null], [$call->getUserId(), $call->getConversationId()]);
        self::assertSame((int) round(MockOllama::TRANSCRIPTION_COST / self::INPUT_PRICE), $call->getPromptTokens());
    }

    /**
     * Placed in the text area rather than sent, its cost once showed in the composer's "$" only at the next render.
     */
    public function testItTellsTheConversationsPageSoTheComposersCostShowsAtOnce(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->speak(['conversation' => $conversation->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        self::assertSame(['#conversation, #context-status'], $this->liveTargets($conversation));
    }

    public function testSentWithTheMessageItsCostGoesUnderTheBubbleAndTheAnswerIsReadAloud(): void
    {
        $owner = $this->owner();
        $owner->setSpeechAutoplay(SpeechAutoplay::Microphone);
        self::getContainer()->get(UserManager::class)->save($owner);
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $answer = $this->speak(['conversation' => $conversation->getId()->toRfc4122()]);
        self::assertIsArray($answer);
        self::assertIsInt($answer['call']);
        // Someone else's transcription, whose id would be sent by hand: it stays where it is.
        $other = $this->owner(email: 'paul@example.test');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($foreign = new ModelCall(new \DateTimeImmutable(), 'mistralai/voxtral-mini-transcribe-3-0', 0.001, $other->getId(), promptTokens: 700, kind: ModelCallKind::Transcription));
        $entityManager->flush();

        $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['message' => ['text' => self::TEXT, 'transcriptions' => $answer['call'].','.$foreign->getId()]], 'send');
        self::assertResponseIsSuccessful();

        $turn = self::getContainer()->get(TurnRepository::class)->latest($conversation->getId())?->getId();
        self::assertNotNull($turn);
        self::assertSame([$conversation->getId()->toRfc4122(), $turn], [$this->call($answer['call'])->getConversationId()?->toRfc4122(), $this->call($answer['call'])->getTurnId()]);
        self::assertNull($this->call($foreign->getId())->getTurnId(), 'Only the account\'s own transcriptions.');
        self::assertSame(0, self::getContainer()->get(ModelCallRepository::class)->tokensOfTurn($turn), 'Never in the turn\'s budget.');

        // The turn ends: its bubble shows what the spoken question cost, and its answer is read without a click.
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question(self::TEXT, $turn),
            Message::ofAssistant('Douze.'),
        ));
        self::getContainer()->get(TurnProgress::class)->finish($turn, TurnStatus::Finished, from: TurnStatus::active());
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        self::assertMatchesRegularExpression('/^Tokens: '.$this->call($answer['call'])->getPromptTokens().'\n/', (string) $crawler->filter('.chat-bubble .chat-turn-usage .chat-usage')->attr('data-bs-title'));
        self::assertSame('true', $crawler->filter('.chat-bubble .btn-listen')->attr('data-speech-autoplay-value'), 'Asked into the microphone: read aloud.');
    }

    public function testALongDictationIsSentWithAllItsRecordings(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $answer = $this->speak(['conversation' => $conversation->getId()->toRfc4122()]);
        self::assertIsArray($answer);
        self::assertIsInt($answer['call']);
        // 25 recordings: the composer shows no error of this hidden field, so a refusal would be silent.
        $ids = [...range(900_001, 900_024), $answer['call']];

        $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['message' => ['text' => self::TEXT, 'transcriptions' => implode(',', $ids)]], 'send');

        $turn = self::getContainer()->get(TurnRepository::class)->latest($conversation->getId())?->getId();
        self::assertNotNull($turn, 'The message was sent.');
        self::assertSame($turn, $this->call($answer['call'])->getTurnId());
    }

    public function testAFirstMessageBringsItsTranscriptionToTheNewConversation(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);
        $answer = $this->speak(['connector' => $this->paid]);
        self::assertIsArray($answer);
        self::assertIsInt($answer['call']);

        $this->createLiveComponent('NewConversation', [], $this->client)
            ->submitForm(['message' => ['connector' => $this->paid, 'text' => self::TEXT, 'transcriptions' => (string) $answer['call']]], 'send');

        $conversation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findOneBy([]);
        self::assertInstanceOf(Conversation::class, $conversation);
        self::assertSame([$conversation->getId()->toRfc4122(), self::getContainer()->get(TurnRepository::class)->latest($conversation->getId())?->getId()], [$this->call()->getConversationId()?->toRfc4122(), $this->call()->getTurnId()]);
    }

    public function testATypedQuestionIsNotReadAloudAfterAMicrophoneQuestion(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question('Bonjour', '019a0000-0000-7000-8000-000000000001'),
            Message::ofAssistant('Bonjour !'),
        ));
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        self::assertSame('false', $crawler->filter('.chat-bubble .btn-listen')->attr('data-speech-autoplay-value'));
    }

    public function testTheComposerHasAMicrophoneThatSendsAsTheAccountWants(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        $composer = $crawler->filter('.composer[data-controller="microphone"]');
        self::assertCount(1, $composer);
        self::assertCount(1, $composer->filter('.composer-mic'));
        self::assertSame('Ask a question out loud', $composer->filter('.composer-mic')->attr('aria-label'));
        self::assertIcon('bi:mic-fill', $composer->filter('.composer-mic > svg'));
        self::assertSame(['/transcription', 'true', $conversation->getId()->toRfc4122()], [$composer->attr('data-microphone-url-value'), $composer->attr('data-microphone-send-value'), $composer->attr('data-microphone-conversation-value')]);

        $owner->setTranscriptionAction(TranscriptionAction::Edit);
        self::getContainer()->get(UserManager::class)->save($owner);
        $crawler = $this->client->request('GET', '/');
        self::assertSame(['false', ''], [$crawler->filter('.composer')->attr('data-microphone-send-value'), $crawler->filter('.composer')->attr('data-microphone-conversation-value')]);
        // The model's toggle, or its name when there is a single one, carries the chosen key as its value
        // (microphone_controller.js reads connectorTarget.value).
        $model = $crawler->filter('.composer-agent #message_connector[data-microphone-target="connector"]');
        self::assertCount(1, $model, 'The new conversation\'s model prices the question.');
        self::assertNotEmpty($model->attr('value'));
    }

    public function testALongPressListensForTheWakeWordWithFilesTheSiteServes(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        $composer = $crawler->filter('.composer[data-controller="microphone"]');
        $button = $composer->filter('.composer-mic');
        // What a long press does: in the tooltip, and as the button's description for assistive technologies.
        self::assertSame('Ask a question out loud · Long press: listen for “Okay Nabu”', $button->attr('data-bs-title'));
        self::assertSame('Long press: listen for “Okay Nabu”', $crawler->filter('#'.$button->attr('aria-describedby'))->text());
        self::assertStringContainsString('microphone#press', (string) $button->attr('data-action'));
        self::assertStringContainsString('keydown->microphone#keydown', (string) $button->attr('data-action'));
        self::assertSame('false', $composer->attr('data-microphone-busy-value'), 'No turn running: listening may go on.');

        /** @var array{worker: string, worklet: string, runtime: string, wasm: string, wakeWord: array{manifest: string, model: string}, voice: array{manifest: string, model: string}} $files */
        $files = json_decode((string) $composer->attr('data-microphone-wake-value'), true, flags: \JSON_THROW_ON_ERROR);
        $manifest = $this->served($files['wakeWord']['manifest'], 'application/json');
        self::assertStringContainsString('"wake_word": "Okay Nabu"', $manifest);
        self::assertStringContainsString('"wake_word": "vad"', $this->served($files['voice']['manifest'], 'application/json'));
        $this->served($files['wakeWord']['model']);
        $this->served($files['voice']['model']);
        self::assertStringStartsWith("\0asm", $this->served($files['wasm']));
        self::assertStringContainsString("registerProcessor('capture-processor'", $this->served($files['worklet'], 'text/javascript'));
        // A worker has no import map: it imports nothing by a relative path, and gets the runtime's versioned URL.
        self::assertDoesNotMatchRegularExpression('{^\s*import\s}m', $this->served($files['worker'], 'text/javascript'));
        self::assertStringContainsString('export{', $this->served($files['runtime'], 'text/javascript'));
    }

    /**
     * Fetches an asset as the browser would, and checks that it carries no CSP of its own (NotAnAsset).
     *
     * @param non-empty-string|null $type
     */
    private function served(string $url, ?string $type = null): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $headers = $this->client->getResponse()->headers;
        if (null !== $type) {
            self::assertStringStartsWith($type, (string) $headers->get('Content-Type'), $url);
        }
        self::assertFalse($headers->has('Content-Security-Policy'), $url);
        self::assertFalse($headers->has('Content-Security-Policy-Report-Only'), $url);

        return $this->client->getInternalResponse()->getContent();
    }

    public function testNoMicrophoneWithoutTheRightToPaidModelsOrWithTheConnectorOff(): void
    {
        $local = $this->owner(paid: false, email: 'lea@example.test');
        $this->client->loginUser($local);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('.composer-mic, [data-controller="microphone"]'));
        $this->speak(['connector' => $this->paid]);
        self::assertResponseStatusCodeSame(403, 'The voice follows the right to paid models.');

        $owner = $this->owner();
        $voices = self::getContainer()->get(VoiceConnectors::class);
        $voices->enable($voices->get(ConnectorType::Transcription), false, 'admin@example.test');
        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('.composer-mic'));
        $this->speak(['connector' => $this->paid]);
        self::assertResponseStatusCodeSame(403);

        self::assertCount(0, $this->transcriptionCalls());
    }

    public function testARecordingOverTheLimitIsRefusedBeforeAnyPaidCall(): void
    {
        $this->client->loginUser($this->owner());
        $header = new Filesystem()->readFile($this->audio);

        new Filesystem()->dumpFile($this->audio, str_pad($header, TranscriptionController::MAX_BYTES + 1, "\0"));
        $answer = $this->speak(['connector' => $this->paid]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsArray($answer);
        self::assertArrayHasKey('error', $answer);
        self::assertCount(0, $this->transcriptionCalls());

        new Filesystem()->dumpFile($this->audio, str_pad($header, TranscriptionController::MAX_BYTES, "\0"));
        $this->speak(['connector' => $this->paid]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->transcriptionCalls());
    }

    public function testRefusedRequests(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);

        $this->speak(['connector' => $this->paid], []);
        self::assertResponseStatusCodeSame(400, 'Without the header a cross-site page cannot send.');

        new Filesystem()->dumpFile($this->audio, 'just some text');
        $this->speak(['connector' => $this->paid], type: 'text/plain');
        self::assertResponseStatusCodeSame(415);

        $this->speak(['conversation' => $this->conversationOf($this->owner(email: 'paul@example.test'))->getId()->toRfc4122()]);
        self::assertResponseStatusCodeSame(403, 'Another account\'s conversation.');

        self::assertCount(0, $this->transcriptionCalls());
    }

    public function testOneAccountCannotSpeakMoreThanTenQuestionsAMinute(): void
    {
        // One kernel for every request: the limiter's test storage lives as long as it (rate_limiter.yaml).
        $this->client->disableReboot();
        $owner = $this->owner();
        $this->client->loginUser($owner);
        for ($i = 0; $i < 10; ++$i) {
            $this->speak(['connector' => $this->paid]);
            self::assertResponseIsSuccessful();
        }

        $answer = $this->speak(['connector' => $this->paid]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(['error' => 'Too many messages in a row: wait a minute before sending again.'], $answer);
        self::assertCount(10, $this->transcriptionCalls(), 'The eleventh is not sent.');

        // Another account has its own budget.
        $this->client->loginUser($this->owner(email: 'louis@example.test'));
        $this->speak(['connector' => $this->paid]);
        self::assertResponseIsSuccessful();
    }

    public function testASpentShareRefusesItWithItsReason(): void
    {
        $owner = $this->owner();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // The account's whole share (10M tokens, alone in the envelope) is spent.
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.01, $owner->getId(), promptTokens: 10_000_000));
        $entityManager->flush();
        $this->client->loginUser($owner);

        $answer = $this->speak(['connector' => $this->paid]);

        self::assertResponseStatusCodeSame(429);
        self::assertIsArray($answer);
        self::assertIsString($answer['error']);
        self::assertStringContainsString('share', $answer['error']);
        self::assertCount(0, $this->transcriptionCalls());
    }

    public function testAFailureIsToldWithoutCost(): void
    {
        MockOllama::$transcriptionFailure = 500;
        $this->client->loginUser($this->owner());

        $answer = $this->speak(['connector' => $this->paid]);

        self::assertResponseStatusCodeSame(502);
        self::assertIsArray($answer);
        self::assertSame('Your question could not be written down: try again, or type it.', $answer['error']);
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(ModelCall::class)->findOneBy(['kind' => ModelCallKind::Transcription]));
    }

    public function testOpenRouterOutOfReachIsToldLikeAFailure(): void
    {
        MockOllama::$transcriptionFailure = MockOllama::NETWORK_FAILURE;
        $this->client->loginUser($this->owner());

        $answer = $this->speak(['connector' => $this->paid]);

        self::assertResponseStatusCodeSame(502);
        self::assertIsArray($answer);
        self::assertSame('Your question could not be written down: try again, or type it.', $answer['error']);
    }

    public function testTheAccountChoosesWhatASpokenQuestionDoes(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);
        $component = $this->createLiveComponent('ProfileForm', [], $this->client);

        self::assertSame(['send', 'edit'], $component->render()->crawler()->filter('select[name="profile[transcriptionAction]"] option')->extract(['value']));
        $component->submitForm(['profile' => ['locale' => 'en', 'timezone' => 'UTC', 'speechAutoplay' => 'microphone', 'transcriptionAction' => 'edit']], 'save');

        $saved = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $owner->getId());
        self::assertSame(TranscriptionAction::Edit, $saved?->getTranscriptionAction());

        $this->client->loginUser($this->owner(paid: false, email: 'lea@example.test'));
        self::assertCount(0, $this->createLiveComponent('ProfileForm', [], $this->client)->render()->crawler()->filter('[name="profile[transcriptionAction]"]'));
    }
}
