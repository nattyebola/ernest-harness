<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Model\ConnectorBackends;
use App\Model\ConnectorType;
use App\Tests\MockOllama;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Whether each connector type's service answers.
 */
final class ConnectorBackendsTest extends KernelTestCase
{
    private ConnectorBackends $backends;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->backends = self::getContainer()->get(ConnectorBackends::class);
    }

    public function testOllamaIsProbedOnceAndTheVerdictIsShared(): void
    {
        self::assertTrue($this->backends->isUp(ConnectorType::Ollama));
        self::assertTrue($this->backends->isUp(ConnectorType::Ollama));

        self::assertCount(1, MockOllama::$requests, 'The second answer comes from backends.cache.');
        self::assertStringEndsWith('/api/version', MockOllama::$requests[0]['url']);
        self::assertSame(2.0, MockOllama::$requests[0]['timeout'], 'A stopped Ollama must not hold a page.');
    }

    public function testAStoppedOllamaIsDownUntilItsVerdictExpires(): void
    {
        MockOllama::$ollamaDown = true;
        self::assertFalse($this->backends->isUp(ConnectorType::Ollama));

        MockOllama::$ollamaDown = false;
        self::assertFalse($this->backends->isUp(ConnectorType::Ollama), 'Kept for DOWN_TTL seconds.');

        self::getContainer()->get('backends.cache')->clear();
        self::assertTrue($this->backends->isUp(ConnectorType::Ollama));
    }

    public function testOpenRouterAndTheVoiceNeedAKey(): void
    {
        foreach ([ConnectorType::OpenRouter, ConnectorType::Speech, ConnectorType::Transcription] as $type) {
            self::assertTrue($this->backends->isUp($type), $type->value);
        }

        $keyless = new ConnectorBackends(self::getContainer()->get(HttpClientInterface::class), self::getContainer()->get('backends.cache'), new NullLogger(), '');
        foreach ([ConnectorType::OpenRouter, ConnectorType::Speech, ConnectorType::Transcription] as $type) {
            self::assertFalse($keyless->isUp($type), $type->value);
        }
        self::assertSame([], MockOllama::$requests, 'No request for a key.');
    }
}
