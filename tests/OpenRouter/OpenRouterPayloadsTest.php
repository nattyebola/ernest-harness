<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterModel;
use App\OpenRouter\OpenRouterModelList;
use App\OpenRouter\OpenRouterPayloads;
use App\OpenRouter\OpenRouterRateLimitedClient;
use App\OpenRouter\OpenRouterResultConverter;
use App\Tests\MockOllama;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * OpenRouter answers that differ from what the harness reads are said in the logs, once per field, and change nothing
 * else (the readers go on with their defaults, as before).
 */
final class OpenRouterPayloadsTest extends KernelTestCase
{
    private BufferingLogger $logger;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->logger = new BufferingLogger();
    }

    public function testTheAnswersOfTheMockedApiMatchTheShapes(): void
    {
        $payloads = $this->payloads();

        $payloads->checkEach('GET /models', MockOllama::OPEN_ROUTER_MODELS, OpenRouterModel::shape());
        $payloads->checkEach('GET /models/{id}/endpoints', MockOllama::OPEN_ROUTER_ENDPOINTS['qwen/qwen4-max'], OpenRouterEndpoint::shape());

        self::assertSame([], $this->logs());
    }

    public function testAProblemSharedByManyEntriesIsOneWarningPerField(): void
    {
        $models = MockOllama::OPEN_ROUTER_MODELS;
        unset($models[0]['supported_parameters'], $models[1]['supported_parameters']);
        $models[2]['pricing']['prompt'] = 0.0000001;

        $this->payloads()->checkEach('GET /models', $models, OpenRouterModel::shape());

        $logs = $this->logs();
        self::assertCount(2, $logs);
        [$level, $message, $context] = $logs[0];
        self::assertSame('warning', $level);
        self::assertStringContainsString('app:openrouter:contract', $message);
        self::assertSame(['source' => 'GET /models', 'field' => '[supported_parameters]', 'problem' => 'this field is missing', 'count' => 2, 'total' => 4, 'example' => 'qwen/qwen4-max'], $context);
        self::assertSame('[pricing][prompt]', $logs[1][2]['field']);
        self::assertSame('example/small-coder:batch', $logs[1][2]['example']);
    }

    public function testTheCatalogueSaysAMissingFieldAndStillServesTheModel(): void
    {
        $models = MockOllama::OPEN_ROUTER_MODELS;
        unset($models[0]['supported_parameters']);
        MockOllama::$openRouterModels = $models;
        $container = self::getContainer();
        $list = new OpenRouterModelList($container->get(OpenRouterRateLimitedClient::class), $container->get('openrouter.cache'), $container->get('serializer'), new MockClock(), new NullLogger(), $this->payloads());

        $list->refresh();

        self::assertSame([], $list->find('qwen/qwen4-max')?->supportedParameters);
        $logs = $this->logs();
        self::assertCount(1, $logs);
        self::assertSame('[supported_parameters]', $logs[0][2]['field']);
    }

    public function testAChatAnswerWithoutItsCostIsSaid(): void
    {
        /** @var array{usage: array<string, mixed>} $answer */
        $answer = json_decode(MockOllama::openRouterAnswer('Bonjour', 0.001), true, flags: \JSON_THROW_ON_ERROR);
        unset($answer['usage']['cost']);
        $response = new MockHttpClient(new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR)))->request('POST', 'https://openrouter.ai/api/v1/chat/completions');

        $result = new OpenRouterResultConverter($this->payloads())->convert(new RawHttpResult($response));

        self::assertInstanceOf(TextResult::class, $result);
        self::assertNull($result->getMetadata()->get(OpenRouterResultConverter::METADATA));
        $logs = $this->logs();
        self::assertCount(1, $logs);
        self::assertSame(['POST /chat/completions', '[usage][cost]'], [$logs[0][2]['source'], $logs[0][2]['field']]);
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}> level, message, context
     */
    private function logs(): array
    {
        /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> $logs BufferingLogger keeps them so */
        $logs = $this->logger->cleanLogs();

        return $logs;
    }

    private function payloads(): OpenRouterPayloads
    {
        return new OpenRouterPayloads(self::getContainer()->get(ValidatorInterface::class), $this->logger);
    }
}
