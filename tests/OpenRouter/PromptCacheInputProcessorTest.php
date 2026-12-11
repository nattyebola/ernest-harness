<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\Context\Summarizer;
use App\Model\ModelChoice;
use App\OpenRouter\PromptCacheInputProcessor;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every OpenRouter agent call asks for the prompt cache, which Anthropic and Gemini apply only when asked:
 * one cache point for the whole request, one at the end of the system prompt (CachedSystemMessageNormalizer).
 */
final class PromptCacheInputProcessorTest extends KernelTestCase
{
    use UsesConnectors;

    private ModelChoice $choice;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->choice = self::getContainer()->get(ModelChoice::class);
    }

    protected function tearDown(): void
    {
        $this->choice->reset();
        parent::tearDown();
    }

    public function testTheOpenRouterAgentAsksForTheCacheNextToItsPinnedProvider(): void
    {
        $this->choice->choose(self::openRouter('example/small-coder', ['example-cloud']));
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Bonjour', 0.0009)];

        self::getContainer()->get('ai.agent.open_router')->call(new MessageBag(Message::ofUser('Salut')))->getResult();

        $body = $this->onlyChatBody();
        self::assertSame('example/small-coder', $body['model'] ?? null);
        self::assertSame(['type' => 'ephemeral'], $body['cache_control'] ?? null, 'Top-level: OpenRouter places the cache point itself.');
        self::assertSame(['order' => ['example-cloud'], 'allow_fallbacks' => false], $body['provider'] ?? null, 'A cache lives at one provider: the pinned one.');

        $messages = $body['messages'] ?? null;
        self::assertIsArray($messages);
        self::assertIsArray($messages[0]);
        self::assertSame('system', $messages[0]['role'] ?? null);
        $blocks = $messages[0]['content'] ?? null;
        self::assertIsArray($blocks);
        self::assertCount(1, $blocks, 'The system prompt as one text block...');
        self::assertIsArray($blocks[0]);
        self::assertSame('text', $blocks[0]['type'] ?? null);
        self::assertIsString($blocks[0]['text'] ?? null);
        self::assertNotSame('', $blocks[0]['text']);
        self::assertSame(['type' => 'ephemeral'], $blocks[0]['cache_control'] ?? null, '...with its own cache point, found again by the next turn.');
        self::assertIsArray($messages[1]);
        self::assertSame('user', $messages[1]['role'] ?? null);
    }

    /**
     * A compaction summary is sent once: no cache asked, the system prompt stays a plain string.
     */
    public function testASummaryAsksForNoCache(): void
    {
        $this->choice->choose(self::openRouter('example/small-coder', ['example-cloud']));
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Résumé.', 0.0007)];

        self::getContainer()->get(Summarizer::class)->summarize('example/small-coder', 'Résume.');

        $body = $this->onlyChatBody();
        self::assertArrayNotHasKey('cache_control', $body);
        $messages = $body['messages'] ?? null;
        self::assertIsArray($messages);
        foreach ($messages as $message) {
            self::assertIsArray($message);
            self::assertIsString($message['content'] ?? null, 'Every message as symfony/ai writes it.');
        }
    }

    public function testAnExplicitChoiceOfTheCallerIsKept(): void
    {
        $input = new Input('anthropic/claude-haiku-5.5', new MessageBag(Message::ofUser('Salut')), ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]);

        new PromptCacheInputProcessor()->processInput($input);

        self::assertSame(['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']], $input->getOptions());
    }

    /**
     * Ollama does not know the option: the processor is wired to the OpenRouter agent only.
     */
    public function testTheLocalAgentDoesNotAskForIt(): void
    {
        // In test/dev, the agent is decorated by TraceableAgent (profiler): we read the real agent it wraps.
        $service = new \ReflectionProperty(TraceableAgent::class, 'agent')->getValue(self::getContainer()->get('ai.agent.ollama'));
        self::assertInstanceOf(Agent::class, $service);
        $processors = new \ReflectionProperty(Agent::class, 'inputProcessors')->getValue($service);
        self::assertIsIterable($processors);

        foreach ($processors as $processor) {
            self::assertNotInstanceOf(PromptCacheInputProcessor::class, $processor);
        }
    }

    /**
     * @return array<mixed>
     */
    private function onlyChatBody(): array
    {
        $calls = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')));
        self::assertCount(1, $calls);
        $body = json_decode($calls[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
