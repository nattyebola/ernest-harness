<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ModelCall;
use App\Entity\User;
use App\Message\GenerationCostRequested;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The "Listen" player of the speech connector's form (page "Models"): a sentence read through symfony/ai's OpenRouter
 * platform with the voice chosen in the form, its estimated cost recorded and its exact cost asked for later, kept
 * so that hearing it again costs nothing.
 */
final class VoiceSampleTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
    }

    private function login(bool $admin = true): void
    {
        $user = new User();
        $user->setEmail($admin ? 'admin@example.com' : 'paul@example.com');
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);
        $this->client->loginUser($user);
    }

    private function listen(string $voice = 'fr_marie_happy', string $from = 'same-origin', string $for = 'audio'): void
    {
        $this->client->request('GET', '/admin/voice/sample?'.http_build_query(['model' => 'mistralai/voxtral-mini-tts-3-0', 'provider' => 'mistral/eu', 'voice' => $voice]), server: ['HTTP_SEC_FETCH_SITE' => $from, 'HTTP_SEC_FETCH_DEST' => $for]);
    }

    public function testAnImageOrALinkOfAnAnswerPaysForNothing(): void
    {
        $this->login();

        foreach (['image', 'document'] as $for) {
            $this->listen(for: $for);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertCount(0, $this->speechCalls());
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

    public function testTheAdminHearsTheChosenVoiceWithItsCostEstimatedThenAskedFor(): void
    {
        $this->login();

        $this->listen();

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'audio/mpeg');
        self::assertSame(MockOllama::SPEECH_AUDIO, $this->client->getInternalResponse()->getContent());

        $calls = $this->speechCalls();
        self::assertCount(1, $calls);
        self::assertSame(['mistralai/voxtral-mini-tts-3-0', 'fr_marie_happy', 'mp3', ['only' => ['mistral/eu'], 'allow_fallbacks' => false]], [$calls[0]['model'], $calls[0]['voice'], $calls[0]['response_format'], $calls[0]['provider']]);
        self::assertIsString($calls[0]['input']);

        // No price published for mistral/eu: the model's, per character of the sentence read.
        $call = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ModelCall::class)->findOneBy([]);
        self::assertInstanceOf(ModelCall::class, $call);
        self::assertSame(['mistralai/voxtral-mini-tts-3-0', 'mistral/eu', MockOllama::SPEECH_GENERATION, true, null], [$call->getModel(), $call->getProvider(), $call->getGeneration(), $call->isEstimated(), $call->getUserId()]);
        self::assertEqualsWithDelta(0.000013 * mb_strlen($calls[0]['input']), $call->getCost(), 1e-12);

        $sent = array_values(array_filter(self::getQueuedMessages('async'), static fn (\Symfony\Component\Messenger\Envelope $envelope): bool => $envelope->getMessage() instanceof GenerationCostRequested));
        self::assertCount(1, $sent);
        self::assertEquals(new GenerationCostRequested((int) $call->getId(), MockOllama::SPEECH_GENERATION), $sent[0]->getMessage());
        self::assertSame(GenerationCostRequested::DELAY_MS, $sent[0]->last(DelayStamp::class)?->getDelay(), 'OpenRouter has the exact cost minutes later.');
    }

    public function testHearingTheSameSampleAgainCostsNothing(): void
    {
        $this->login();

        $this->listen();
        $this->listen();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->speechCalls());

        $this->listen('fr_marie_neutral');
        self::assertCount(2, $this->speechCalls(), 'Another voice is another sample.');
    }

    public function testAVoiceTheProviderDoesNotPublishIsNeverSent(): void
    {
        $this->login();

        $this->listen('en_paul_neutral');

        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->speechCalls());
    }

    public function testNoSampleOnceTheHarnessMonthlyDollarsAreSpent(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 50.0));
        $entityManager->flush();
        $this->login();

        $this->listen();

        self::assertResponseStatusCodeSame(429);
        self::assertCount(0, $this->speechCalls(), 'Checked before the call (SharingGuard).');
    }

    public function testAnOpenRouterFailureIsABadGateway(): void
    {
        MockOllama::$speechFailure = 503;
        $this->login();

        $this->listen();

        self::assertResponseStatusCodeSame(502);
    }

    public function testOnlyAnAdminHearsASample(): void
    {
        $this->login(admin: false);

        $this->listen();

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->speechCalls());
    }

    public function testAnotherSiteCannotMakeAnAdminPayForSamples(): void
    {
        $this->login();

        // A link or a script of another site opening the URL: the browser sends the admin's cookie, and says so.
        $this->listen(from: 'cross-site');
        self::assertResponseStatusCodeSame(403);
        $this->listen(from: 'same-site');
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->speechCalls());
    }

    public function testTheFormPlaysTheChosenVoice(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);
        $component->call('edit', ['type' => 'speech']);
        $component->set('voice', 'fr_marie_happy');

        $audio = $component->render()->crawler()->filter('audio#voice-sample-speech');

        self::assertSame('none', $audio->attr('preload'), 'Nothing is synthesized before "play".');
        self::assertSame('/admin/voice/sample?model=mistralai/voxtral-mini-tts-3-0&provider=mistral/eu&voice=fr_marie_happy', urldecode((string) $audio->attr('src')));
        self::assertCount(0, $this->speechCalls());
    }
}
