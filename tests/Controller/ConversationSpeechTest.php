<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\ConversationDeleter;
use App\Chat\TurnMarker;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\VoiceConnectors;
use App\OpenRouter\OpenRouterAudioClient;
use App\Tests\AssertsIcons;
use App\Tests\CapturesLiveSignals;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Voice\SpeechAutoplay;
use App\Voice\TurnSpeech;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * A bubble's answer read aloud: the 🔊 of the thread fetches its chunks from
 * chat_speech, synthesized with the account's voice the first time, their cost on the account's share and under the
 * bubble read, in tokens at the conversation's model's output price.
 */
final class ConversationSpeechTest extends WebTestCase
{
    use AssertsIcons;
    use CapturesLiveSignals;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private const string TURN = '019a0000-0000-7000-8000-000000000001';
    /** What the turn's last text reads as: the announcement before the command is not read, the code is said. */
    private const string SPOKEN = 'There is a.txt. The code is on the screen.';

    private KernelBrowser $client;
    private string $paid;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        $this->paid = self::openRouter();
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
        $conversation = new Conversation(Uuid::v7(), $owner, 'Fichiers', $this->paid);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        $call = new ToolCall('0', 'run_command', ['command' => 'ls']);
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question('List the files', self::TURN),
            Message::ofAssistant('Let me look.'),
            Message::ofAssistant($call),
            Message::ofToolCall($call, 'a.txt'),
            Message::ofAssistant("There is **a.txt**.\n\n```\na.txt\n```"),
        ));

        return $conversation;
    }

    private function listen(Conversation $conversation, int $index = 0, string $turn = self::TURN): void
    {
        $this->client->request('GET', \sprintf('/conversations/%s/turns/%s/speech/%d', $conversation->getId()->toRfc4122(), $turn, $index));
    }

    /**
     * @return list<array<string, mixed>> the bodies of the speech calls sent to OpenRouter
     */
    private function speechCalls(): array
    {
        $calls = array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/audio/speech'));

        /** @var list<array<string, mixed>> $bodies */
        $bodies = array_values(array_map(static fn (array $request): array => (array) json_decode($request['body'], true, flags: \JSON_THROW_ON_ERROR), $calls));

        return $bodies;
    }

    private function speechCall(): ModelCall
    {
        $call = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ModelCall::class)->findOneBy(['kind' => ModelCallKind::Speech]);
        self::assertInstanceOf(ModelCall::class, $call);

        return $call;
    }

    public function testTheOwnerHearsTheTurnsLastTextWithItsCostOnTheShareAndTheTurn(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'audio/mpeg');
        self::assertSame(MockOllama::SPEECH_AUDIO, $this->client->getInternalResponse()->getContent());
        $calls = $this->speechCalls();
        self::assertCount(1, $calls);
        self::assertSame([self::SPOKEN, 'fr_marie_neutral', ['only' => ['mistral/eu'], 'allow_fallbacks' => false]], [$calls[0]['input'], $calls[0]['voice'], $calls[0]['provider']]);

        $call = $this->speechCall();
        self::assertSame([$owner->getId(), $conversation->getId()->toRfc4122(), self::TURN, true], [$call->getUserId(), $call->getConversationId()?->toRfc4122(), $call->getTurnId(), $call->isEstimated()]);
        // The estimate (Voxtral's price per character) in tokens at Qwen4 Max's output price at Alibaba, the pinned provider.
        self::assertEqualsWithDelta(0.000013 * mb_strlen(self::SPOKEN), $call->getCost(), 1e-12);
        self::assertSame((int) round(0.000013 * mb_strlen(self::SPOKEN) / 0.000004275), $call->getCompletionTokens());
    }

    public function testTheSessionIsReleasedBeforeTheCallSoTheOtherRequestsOfThePageAreNotHeld(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $sessionOpen = [];
        MockOllama::$onRequest = static function (string $method, string $url) use (&$sessionOpen): void {
            if (str_ends_with($url, '/api/v1/audio/speech')) {
                $sessionOpen[] = self::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class)->getSession()->isStarted();
            }
        };

        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        self::assertSame([false], $sessionOpen, 'PHP keeps the session file locked while it is open.');
    }

    /** @return iterable<string, array{int}> */
    public static function failures(): iterable
    {
        yield 'OpenRouter refuses' => [500];
        yield 'OpenRouter out of reach' => [MockOllama::NETWORK_FAILURE];
    }

    #[DataProvider('failures')]
    public function testAFailureIsABadGatewayNeverKept(int $failure): void
    {
        MockOllama::$speechFailure = $failure;
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);

        self::assertResponseStatusCodeSame(502);
        self::assertSame('0', $this->client->getResponse()->headers->getCacheControlDirective('max-age'), 'The browser asks again.');
    }

    /**
     * PHP cuts a web request at 30 s, a fatal error that skips every "finally": a provider that stops sending a chunk
     * would leave the chunk's lock held 120 s, and the next click would die waiting for it. The call ends first, and a
     * waiter gives up in time.
     */
    public function testTheCallEndsBeforePhpCutsTheRequest(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        $calls = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/audio/speech')));
        self::assertSame([[OpenRouterAudioClient::MAX_DURATION, OpenRouterAudioClient::IDLE_TIMEOUT]], array_map(static fn (array $request): array => [$request['max_duration'], $request['timeout']], $calls));
    }

    public function testAChunkStillBeingReadElsewhereIsWaitedForThenRefusedNeverPaidTwice(): void
    {
        // The wait goes by without sleeping (set before anything uses the clock).
        self::getContainer()->set('clock', $clock = new MockClock('2026-12-05 15:00:00'));
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $elsewhere = self::getContainer()->get(LockFactory::class)->createLock(TurnSpeech::lockKey(self::TURN, 0), TurnSpeech::LOCK_TTL, autoRelease: false);
        self::assertTrue($elsewhere->acquire());

        $this->listen($conversation);

        self::assertResponseStatusCodeSame(503);
        self::assertSame('0', $this->client->getResponse()->headers->getCacheControlDirective('max-age'), 'The browser asks again.');
        self::assertSame([], $this->speechCalls());
        self::assertSame('2026-12-05 15:00:08', $clock->now()->format('Y-m-d H:i:s'), 'It waited LOCK_WAIT.');

        $elsewhere->release();
        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->speechCalls());
    }

    public function testHearingItAgainCostsNothing(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);
        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->speechCalls());
    }

    /**
     * The bubble's and the composer's "$" and the share gauge once showed a reading's cost only at the next render.
     */
    public function testAPaidChunkTellsThePageSoItsCostShowsAtOnce(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);
        self::assertResponseIsSuccessful();
        self::assertSame(['#conversation, #context-status'], $this->liveTargets($conversation), 'The thread (its bubbles) and the composer\'s "Context" (cost and share) re-render.');

        $this->listen($conversation);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->liveTargets($conversation), 'Heard again from the disk: nothing was paid, nothing to tell.');
    }

    public function testNoSuchChunkOrTurn(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation, 1);
        self::assertResponseStatusCodeSame(404);
        $this->listen($conversation, 0, '019a0000-0000-7000-8000-000000000002');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->speechCalls());
    }

    public function testTheAccountsVoiceAndTheDefaultOneWhenItIsGone(): void
    {
        $owner = $this->owner();
        $owner->setVoice('fr_marie_happy');
        self::getContainer()->get(UserManager::class)->save($owner);
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $this->listen($conversation);
        self::assertSame('fr_marie_happy', $this->speechCalls()[0]['voice']);

        // The admin pins another provider, which does not publish that voice: the connector's voice, without a word.
        $voices = self::getContainer()->get(VoiceConnectors::class);
        $voices->choose($voices->get(ConnectorType::Speech), 'mistralai/voxtral-mini-tts-3-0', 'mistral/zdr', 'fr_marie_neutral', 'admin@example.test');
        $this->listen($conversation);

        self::assertResponseIsSuccessful();
        self::assertSame(['fr_marie_neutral', ['only' => ['mistral/zdr'], 'allow_fallbacks' => false]], [$this->speechCalls()[1]['voice'], $this->speechCalls()[1]['provider']]);
    }

    public function testOnlyTheOwnerAllowedPaidModelsHearsIt(): void
    {
        $conversation = $this->conversationOf($this->owner());

        $this->client->loginUser($this->owner(email: 'paul@example.test'));
        $this->listen($conversation);
        self::assertResponseStatusCodeSame(403, 'Another account.');

        $local = $this->owner(paid: false, email: 'lea@example.test');
        $this->client->loginUser($local);
        $this->listen($this->conversationOf($local));
        self::assertResponseStatusCodeSame(403, 'The voice follows the right to paid models.');

        self::assertCount(0, $this->speechCalls());
    }

    public function testNothingIsReadWhileTheSpeechConnectorIsOff(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $voices = self::getContainer()->get(VoiceConnectors::class);
        $voices->enable($voices->get(ConnectorType::Speech), false, 'admin@example.test');
        $this->client->loginUser($owner);

        $this->listen($conversation);

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->speechCalls());
    }

    public function testASpentShareRefusesItButNotTheTurnsBudget(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // The turn read used twice its budget (app.sharing turn_tokens: 1M): it is over, its answer is still read.
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.01, $owner->getId(), $conversation->getId(), promptTokens: 2_000_000, turnId: self::TURN));
        $entityManager->flush();
        $this->client->loginUser($owner);

        $this->listen($conversation);
        self::assertResponseIsSuccessful();

        // The account's whole share (10M tokens, alone in the envelope) is spent: nothing more is read.
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.01, $owner->getId(), promptTokens: 10_000_000));
        $entityManager->flush();
        $this->listen($conversation, 0, self::TURN);
        self::assertResponseIsSuccessful('Already synthesized: kept, nothing to pay.');
        new Filesystem()->remove(self::getContainer()->getParameter('app.speech_dir'));
        $this->listen($conversation);

        self::assertResponseStatusCodeSame(429);
        self::assertCount(1, $this->speechCalls());
    }

    public function testTheBubbleHasItsSpeakerAndShowsWhatReadingItCost(): void
    {
        $owner = $this->owner();
        $owner->setSpeechAutoplay(SpeechAutoplay::Always);
        self::getContainer()->get(UserManager::class)->save($owner);
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        $button = $crawler->filter('.chat-bubble .btn-listen');
        self::assertCount(1, $button);
        // A decorative speaker named by the button's label; its waves pulse while loading (app.css: its first two paths).
        self::assertNotEmpty($button->attr('aria-label'));
        self::assertIcon('bi:volume-up', $button->filter('svg'));
        self::assertCount(3, $button->filter('svg path'), 'Far wave, middle wave, then the speaker with its near wave.');
        self::assertSame(['1', self::TURN, 'true'], [$button->attr('data-speech-count-value'), $button->attr('data-speech-turn-value'), $button->attr('data-speech-autoplay-value')]);
        self::assertMatchesRegularExpression('~/turns/'.self::TURN.'/speech/0\?v=[0-9a-f]{8}$~', (string) $button->attr('data-speech-url-value'));
        // Replaced whole by each re-render a reading brings (its cost): the focus goes to the new button (assets/live/focus.js).
        self::assertSame(['listen-'.self::TURN, 'listen-'.self::TURN], [$button->attr('id'), $button->attr('data-focus-after-render')]);
        self::assertCount(0, $crawler->filter('.chat-bubble .chat-turn-usage'), 'Nothing paid yet (the turn ran on a model that reported nothing).');

        $this->listen($conversation);
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        $tokens = $this->speechCall()->getCompletionTokens();
        self::assertMatchesRegularExpression('/^Tokens: '.$tokens.'\n/', (string) $crawler->filter('.chat-bubble .chat-turn-usage .chat-usage')->attr('data-bs-title'), 'Reading it aloud is in its "$".');
    }

    public function testAnotherVoiceOrLanguageIsAnotherUrlForTheBrowsersCache(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $url = function () use ($conversation): string {
            $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

            return (string) $crawler->filter('.chat-bubble .btn-listen')->attr('data-speech-url-value');
        };

        // The kernel is rebooted between two requests: the account is read again before each change.
        $change = static function (\Closure $change) use ($owner): void {
            $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $owner->getId());
            self::assertInstanceOf(User::class, $user);
            $change($user);
            self::getContainer()->get(UserManager::class)->save($user);
        };

        $first = $url();
        $change(static fn (User $user) => $user->setVoice('fr_marie_happy'));
        $second = $url();
        $change(static fn (User $user) => $user->setLocale('fr'));
        $third = $url();

        self::assertCount(3, array_unique([$first, $second, $third]));
        // The chunk is served whatever its version: "v" is only for the browser's cache.
        $this->client->request('GET', $third);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'audio/mpeg');
    }

    public function testNoSpeakerWithoutTheRightToPaidModels(): void
    {
        $owner = $this->owner(paid: false);
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.btn-listen'));
    }

    public function testTheAudioGoesWithTheConversation(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $this->listen($conversation);
        $directory = self::getContainer()->getParameter('app.speech_dir').'/'.$owner->getId().'/'.$conversation->getId()->toRfc4122();
        self::assertDirectoryExists($directory);

        self::getContainer()->get(ConversationDeleter::class)->delete(self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId()) ?? self::fail('No conversation.'));

        self::assertDirectoryDoesNotExist($directory);
    }

    public function testTheAudioGoesWithTheAccount(): void
    {
        $owner = $this->owner();
        $conversation = $this->conversationOf($owner);
        $this->client->loginUser($owner);
        $this->listen($conversation);
        $directory = self::getContainer()->getParameter('app.speech_dir').'/'.$owner->getId();
        self::assertDirectoryExists($directory);

        self::getContainer()->get(UserManager::class)->delete(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $owner->getId()) ?? self::fail('No account.'));

        self::assertDirectoryDoesNotExist($directory);
    }

    public function testTheAccountChoosesItsVoiceAndWhenAnswersAreRead(): void
    {
        $owner = $this->owner();
        $this->client->loginUser($owner);
        $component = $this->createLiveComponent('ProfileForm', [], $this->client);

        $form = $component->render()->crawler();
        self::assertSame(['', 'fr_marie_happy', 'fr_marie_neutral'], $form->filter('select[name="profile[voice]"] option')->extract(['value']));
        self::assertSame('Default voice (fr_marie_neutral)', $form->filter('select[name="profile[voice]"] option')->first()->text());
        self::assertSame(['never', 'microphone', 'always'], $form->filter('select[name="profile[speechAutoplay]"] option')->extract(['value']));
        // The help shows the speaker icon of a bubble, decorative, beside the button's name.
        $help = $form->filter('#profile_speechAutoplay_help');
        self::assertSame('On each answer, the “Listen to the answer” button reads it at any time.', $help->text());
        self::assertSame('true', $help->filter('svg.bi')->attr('aria-hidden'));

        $component->submitForm(['profile' => ['locale' => 'en', 'timezone' => 'UTC', 'voice' => 'fr_marie_happy', 'speechAutoplay' => 'always']], 'save');

        $saved = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $owner->getId());
        self::assertSame(['fr_marie_happy', SpeechAutoplay::Always], [$saved?->getVoice(), $saved?->getSpeechAutoplay()]);
    }

    public function testNoVoicePreferenceWithoutTheRightToPaidModels(): void
    {
        $this->client->loginUser($this->owner(paid: false));

        $form = $this->createLiveComponent('ProfileForm', [], $this->client)->render()->crawler();

        self::assertCount(0, $form->filter('[name="profile[voice]"], [name="profile[speechAutoplay]"]'));
    }
}
