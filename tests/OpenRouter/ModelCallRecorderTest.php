<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\Chat\CurrentConversation;
use App\Context\PromptOverhead;
use App\Context\Summarizer;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\User;
use App\Message\GenerationCostRequested;
use App\MessageHandler\GenerationCostHandler;
use App\OpenRouter\OpenRouterResultConverter;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * OpenRouter's exact cost of each call (usage.cost), read through symfony/ai's ResultEvent hook, then recorded.
 */
final class ModelCallRecorderTest extends KernelTestCase
{
    use UsesConnectors;

    private EntityManagerInterface $entityManager;
    private string $connector;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        MockOllama::reset();
        $this->connector = self::openRouter();
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(CurrentConversation::class)->reset();
        parent::tearDown();
    }

    public function testAnAnswerCarriesItsExactCostAndTheCallIsRecorded(): void
    {
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Bonjour', 0.0042)];

        $result = $this->platform()->invoke('qwen/qwen4-max', new MessageBag(Message::ofUser('Salut')));

        self::assertSame('Bonjour', $result->asText());
        self::assertSame(['cost' => 0.0042, 'provider' => 'Alibaba', 'generation' => 'gen-test-1'], $result->getMetadata()->get(OpenRouterResultConverter::METADATA));
        $call = $this->onlyCall();
        self::assertSame('qwen/qwen4-max', $call->getModel());
        self::assertSame(0.0042, $call->getCost());
        self::assertSame('Alibaba', $call->getProvider());
        self::assertSame([1200, 30, 1000], [$call->getPromptTokens(), $call->getCompletionTokens(), $call->getCachedTokens()]);
        self::assertSame('gen-test-1', $call->getGeneration());
        self::assertNull($call->getUserId(), 'A console call: no account.');
        self::assertNull($call->getTurnId());
        self::assertSame(mb_strlen('Salut'), $call->getSentChars(), 'Its size as sent, to learn the model\'s characters per token (TokenCalibration); no tool sent, none counted.');
        self::assertSame(0, $call->getAttachmentTokens());
    }

    public function testAStreamedAnswerIsRecordedOnceCompleteWithTheWorkersConversation(): void
    {
        $conversation = $this->conversation();
        self::getContainer()->get(CurrentConversation::class)->set($conversation, '0193d1a0-0000-7000-8000-000000000001');
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('Bonjour', 0.0011)];

        $tools = self::getContainer()->get('ai.toolbox.open_router')->getTools();
        $result = $this->platform()->invoke('qwen/qwen4-max', new MessageBag(Message::ofUser('Salut')), ['stream' => true, 'tools' => $tools]);
        $text = '';
        foreach ($result->asStream() as $delta) {
            $text .= $delta instanceof TextDelta ? $delta->getText() : '';
        }

        self::assertSame('Bonjour', $text);
        $call = $this->onlyCall();
        self::assertSame(0.0011, $call->getCost());
        self::assertSame($conversation->getOwner()->getId(), $call->getUserId());
        self::assertTrue($conversation->getId()->equals($call->getConversationId()));
        self::assertSame('0193d1a0-0000-7000-8000-000000000001', $call->getTurnId(), 'The turn, for its token budget.');
        self::assertFalse($call->isEstimated(), 'Its row, written at the first chunk, is settled by the last one.');
        self::assertSame([900, 12], [$call->getPromptTokens(), $call->getCompletionTokens()]);
        self::assertSame($this->sentChars('Salut'), $call->getSentChars(), 'Written with the row at the first chunk, the tools it carried counted.');

        // The reading put off at the first chunk finds nothing to do.
        $this->readTheGenerationLater();
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_contains($request['url'], '/generation')));
    }

    /**
     * "Stop" cuts a stream before its last chunk, the only one with the cost. Its row, written at its first
     * chunk, gets the cost and tokens OpenRouter billed from the generation, read later.
     */
    public function testAStreamCutBeforeItsCostIsStillRecordedThenSettled(): void
    {
        $conversation = $this->conversation();
        self::getContainer()->get(CurrentConversation::class)->set($conversation, '0193d1a0-0000-7000-8000-000000000001');
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('Bonjour', 0.0011)];

        $result = $this->platform()->invoke('qwen/qwen4-max', new MessageBag(Message::ofUser('Salut')), ['stream' => true]);
        foreach ($result->asStream() as $delta) {
            // The first text arrives: the user stops the turn (TurnRunner cancels the execution, the stream is dropped).
            break;
        }
        unset($result);

        $call = $this->onlyCall();
        self::assertTrue($call->isEstimated());
        self::assertSame(0.0, $call->getCost());
        self::assertSame('gen-test-2', $call->getGeneration());
        self::assertSame('Alibaba', $call->getProvider());
        self::assertSame($conversation->getOwner()->getId(), $call->getUserId());
        self::assertSame('0193d1a0-0000-7000-8000-000000000001', $call->getTurnId());

        MockOllama::$openRouterGenerations['gen-test-2'] = 0.0009;
        $this->readTheGenerationLater();

        $call = $this->onlyCall();
        self::assertFalse($call->isEstimated());
        self::assertSame(0.0009, $call->getCost());
        self::assertSame([900, 7, 100], [$call->getPromptTokens(), $call->getCompletionTokens(), $call->getCachedTokens()]);
    }

    /**
     * Runs the reading of the generation that the first chunk put off, as the worker would once its delay is over.
     */
    private function readTheGenerationLater(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $readings = array_values(array_filter($transport->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof GenerationCostRequested));
        self::assertCount(1, $readings);
        self::assertSame(GenerationCostRequested::CHAT_DELAY_MS, $readings[0]->last(DelayStamp::class)?->getDelay());
        $message = $readings[0]->getMessage();
        self::assertInstanceOf(GenerationCostRequested::class, $message);
        self::getContainer()->get(GenerationCostHandler::class)($message);
    }

    public function testACompactionSummaryIsCountedToo(): void
    {
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Résumé.', 0.0007)];

        self::getContainer()->get(Summarizer::class)->summarize('qwen/qwen4-max', 'Résume la conversation.');

        $call = $this->onlyCall();
        self::assertSame(0.0007, $call->getCost());
        self::assertLessThan(mb_strlen(self::getContainer()->get(PromptOverhead::class)->tools()), $call->getSentChars(), 'A summary carries no tool: none counted.');
    }

    /**
     * The question plus the tool definitions an agent's call carries.
     */
    private function sentChars(string $question): int
    {
        return mb_strlen($question) + mb_strlen(self::getContainer()->get(PromptOverhead::class)->tools());
    }

    private function platform(): PlatformInterface
    {
        return self::getContainer()->get('ai.platform.openrouter');
    }

    private function onlyCall(): ModelCall
    {
        $this->entityManager->clear();
        $calls = $this->entityManager->getRepository(ModelCall::class)->findAll();
        self::assertCount(1, $calls);

        return $calls[0];
    }

    private function conversation(): Conversation
    {
        $owner = new User();
        $owner->setEmail('marie@example.com');
        // Granted the paid model, so that the account has a share of the envelope (SharingGuard).
        $owner->setModelAccess([$this->connector => true]);
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $this->entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $this->connector);
        $this->entityManager->persist($conversation);
        $this->entityManager->flush();

        return $conversation;
    }
}
