<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\OllamaGenerationLimitInputProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class OllamaGenerationLimitInputProcessorTest extends KernelTestCase
{
    public function testBoundsTheGeneration(): void
    {
        $input = new Input('qwen3:14b', new MessageBag(Message::ofUser('Bonjour')), ['stream' => true]);

        new OllamaGenerationLimitInputProcessor()->processInput($input);

        self::assertSame(['stream' => true, 'num_predict' => OllamaGenerationLimitInputProcessor::MAX_TOKENS], $input->getOptions());
    }

    public function testKeepsAnExplicitLimit(): void
    {
        $input = new Input('qwen3:14b', new MessageBag(Message::ofUser('Bonjour')), ['num_predict' => 100]);

        new OllamaGenerationLimitInputProcessor()->processInput($input);

        self::assertSame(['num_predict' => 100], $input->getOptions());
    }

    /**
     * The wiring matters as much as the code: OpenRouter does not know num_predict.
     */
    #[DataProvider('agents')]
    public function testOnlyRegisteredForTheLocalAgent(string $agent, bool $expected): void
    {
        // In test/dev, the agent is decorated by TraceableAgent (profiler): we read the real agent it wraps.
        $service = self::getContainer()->get($agent);
        if ($service instanceof TraceableAgent) {
            $service = new \ReflectionProperty(TraceableAgent::class, 'agent')->getValue($service);
        }
        self::assertInstanceOf(Agent::class, $service);
        $processors = new \ReflectionProperty(Agent::class, 'inputProcessors')->getValue($service);
        self::assertIsIterable($processors);

        $registered = false;
        foreach ($processors as $processor) {
            $registered = $registered || $processor instanceof OllamaGenerationLimitInputProcessor;
        }

        self::assertSame($expected, $registered);
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function agents(): iterable
    {
        yield 'Ollama' => ['ai.agent.ollama', true];
        yield 'OpenRouter' => ['ai.agent.open_router', false];
    }
}
