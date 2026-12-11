<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Entity\User;
use App\Message\GenerationCostRequested;
use App\MessageHandler\GenerationCostHandler;
use App\Tests\CapturesLiveSignals;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * A speech call's estimated cost replaced by OpenRouter's once it has it.
 */
final class GenerationCostHandlerTest extends KernelTestCase
{
    use CapturesLiveSignals;
    use UsesConnectors;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function estimatedCall(): ModelCall
    {
        $call = new ModelCall(new \DateTimeImmutable(), 'mistralai/voxtral-mini-tts-3-0', 0.0011, provider: 'mistral/eu', generation: 'gen-tts-42', estimated: true, kind: ModelCallKind::Speech);
        $this->entityManager->persist($call);
        $this->entityManager->flush();

        return $call;
    }

    /**
     * @return list<GenerationCostRequested>
     */
    private function requestedAgain(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof GenerationCostRequested));
    }

    public function testTheExactCostReplacesTheEstimate(): void
    {
        $call = $this->estimatedCall();
        MockOllama::$openRouterGenerations['gen-tts-42'] = 0.0012144;

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42'));

        $this->entityManager->refresh($call);
        self::assertSame([0.0012144, 'Mistral', false], [$call->getCost(), $call->getProvider(), $call->isEstimated()]);
        self::assertSame([], $this->requestedAgain());
    }

    public function testNotThereYetItIsAskedAgainTwoMinutesLater(): void
    {
        $call = $this->estimatedCall();

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42', 3));

        $this->entityManager->refresh($call);
        self::assertTrue($call->isEstimated());
        self::assertEquals([new GenerationCostRequested((int) $call->getId(), 'gen-tts-42', 4)], $this->requestedAgain());
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame(GenerationCostRequested::DELAY_MS, $transport->getSent()[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testAfterTheLastAttemptTheEstimateStays(): void
    {
        $call = $this->estimatedCall();

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42', GenerationCostRequested::MAX_ATTEMPTS));

        $this->entityManager->refresh($call);
        self::assertSame([0.0011, true], [$call->getCost(), $call->isEstimated()]);
        self::assertSame([], $this->requestedAgain());
    }

    public function testACallAlreadyCorrectedOrDeletedIsLeftAlone(): void
    {
        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested(999_999, 'gen-tts-42'));

        self::assertSame([], $this->requestedAgain());
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_contains($request['url'], '/generation')));
    }

    /**
     * @return array{Conversation, ModelCall} a conversation and the estimated call that read one of its answers aloud
     */
    private function answerReadAloud(): array
    {
        $owner = new User();
        $owner->setEmail('marie@example.test');
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $this->entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Fichiers', self::openRouter());
        $this->entityManager->persist($conversation);
        $call = new ModelCall(new \DateTimeImmutable(), 'mistralai/voxtral-mini-tts-3-0', 0.0011, $owner->getId(), $conversation->getId(), completionTokens: 257, generation: 'gen-tts-42', estimated: true, kind: ModelCallKind::Speech);
        $this->entityManager->persist($call);
        $this->entityManager->flush();

        return [$conversation, $call];
    }

    public function testAnAnswerReadAloudGetsItsTokensFromTheExactCost(): void
    {
        [$conversation, $call] = $this->answerReadAloud();
        MockOllama::$openRouterGenerations['gen-tts-42'] = 0.0012144;

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42'));

        $this->entityManager->refresh($call);
        // Qwen4 Max's output price at Alibaba, the conversation's pinned provider.
        self::assertSame([0.0012144, (int) round(0.0012144 / 0.000004275)], [$call->getCost(), $call->getCompletionTokens()]);
        // The "$" of the page show the exact cost without a reload.
        self::assertSame(['#conversation, #context-status'], $this->liveTargets($conversation));
    }

    public function testNotThereYetThePageIsNotTold(): void
    {
        [$conversation, $call] = $this->answerReadAloud();

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42'));

        self::assertSame([], $this->liveTargets($conversation));
    }

    public function testTheConversationGoneTheTokensFollowTheCostInProportion(): void
    {
        $call = new ModelCall(new \DateTimeImmutable(), 'mistralai/voxtral-mini-tts-3-0', 0.001, 7, Uuid::v7(), completionTokens: 200, generation: 'gen-tts-42', estimated: true, kind: ModelCallKind::Speech);
        $this->entityManager->persist($call);
        $this->entityManager->flush();
        MockOllama::$openRouterGenerations['gen-tts-42'] = 0.0012;

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42'));

        $this->entityManager->refresh($call);
        self::assertSame([0.0012, 240], [$call->getCost(), $call->getCompletionTokens()]);
    }

    public function testAnAdminsSampleHasNoTokens(): void
    {
        $call = $this->estimatedCall();
        MockOllama::$openRouterGenerations['gen-tts-42'] = 0.0012144;

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-tts-42'));

        $this->entityManager->refresh($call);
        self::assertNull($call->getCompletionTokens(), 'No account, no share to take from.');
    }

    /**
     * A stream cut by "Stop" before its last chunk. Its row, written at its first chunk with a cost of 0, gets
     * the cost and the tokens OpenRouter billed.
     */
    public function testAStreamCutBeforeItsCostGetsItFromTheGeneration(): void
    {
        $call = new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.0, 7, Uuid::v7(), provider: 'Alibaba', generation: 'gen-cut-1', turnId: '0193d1a0-0000-7000-8000-000000000001', estimated: true);
        $this->entityManager->persist($call);
        $this->entityManager->flush();
        MockOllama::$openRouterGenerations['gen-cut-1'] = 0.0042;

        self::getContainer()->get(GenerationCostHandler::class)(new GenerationCostRequested((int) $call->getId(), 'gen-cut-1'));

        $this->entityManager->refresh($call);
        self::assertFalse($call->isEstimated());
        self::assertSame(0.0042, $call->getCost());
        self::assertSame([900, 7, 100], [$call->getPromptTokens(), $call->getCompletionTokens(), $call->getCachedTokens()]);
        self::assertSame('Mistral', $call->getProvider(), 'The provider that actually served it.');
    }
}
