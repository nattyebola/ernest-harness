<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Chat\Guard\EmptyAnswer;
use App\Chat\TurnOutcome;
use App\Repository\TurnMetricsRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * agent:chat runs the same turn as the worker (TurnRunner): the evals measure the web harness.
 */
final class AgentChatCommandTest extends KernelTestCase
{
    use UsesConnectors;

    private UuidV7 $conversationId;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->conversationId = Uuid::v7();
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    /**
     * The console (and the evals) retries an empty answer like the worker, rather than giving up on the turn.
     */
    public function testAnEmptyAnswerIsRetriedLikeInTheWorkerAndTheTurnIsReported(): void
    {
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('', 0.0002), MockOllama::openRouterStream('Bonjour Léa !', 0.0003)];

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('agent:chat'));
        $tester->setInputs(['Bonjour', '/quit']);
        // No --connector: the first OpenRouter connector, after a local one.
        self::ollama();
        $connector = self::openRouter();
        $tester->execute(['--locale' => 'fr', '--conversation' => $this->conversationId->toRfc4122()]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Harness check: empty answer', $display, 'The retry is announced.');
        self::assertMatchesRegularExpression('/\n\s*Agent\s*\n\s*Bonjour Léa !/', $display, 'The answer under the "Agent" header, once the turn is over.');
        self::assertStringContainsString('Reported by the provider for the turn: 2 model calls, 1800 input tokens, 24 output tokens, $0.0005', $display, 'Both calls of the turn, retry included.');

        $messages = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations')->load($this->conversationId)->getMessages();
        $last = end($messages);
        self::assertInstanceOf(AssistantMessage::class, $last);
        self::assertSame('Bonjour Léa !', $last->asText());

        $metrics = self::getContainer()->get(TurnMetricsRepository::class)->findBy(['conversationId' => $this->conversationId]);
        self::assertCount(1, $metrics);
        self::assertSame([$connector, TurnOutcome::ANSWERED, 2, [EmptyAnswer::NAME], 1800, 24, null], [
            $metrics[0]->getConnector(), $metrics[0]->getOutcome(), $metrics[0]->getModelCalls(), $metrics[0]->getRetries(),
            $metrics[0]->getPromptTokens(), $metrics[0]->getCompletionTokens(), $metrics[0]->getUserId(),
        ], 'The console turn is recorded like a worker turn, without an account.');
    }

    public function testAnotherModelIsRefusedOnALocalConnector(): void
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('agent:chat'));

        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessageIsOrContains('OpenRouter connector only');

        $tester->execute(['--connector' => self::ollama(), '--model' => 'example/small-coder']);
    }
}
