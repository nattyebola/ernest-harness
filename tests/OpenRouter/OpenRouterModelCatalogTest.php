<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterModelList;
use App\Tests\MockOllama;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

final class OpenRouterModelCatalogTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    public function testThePlatformKnowsAModelWithAModalityTheBridgeDoesNotKnow(): void
    {
        // The bridge's own API catalogue throws on the first model with a video output, for every model.
        $model = $this->platform()->getModelCatalog()->getModel('example/video-maker');

        self::assertTrue($model->supports(Capability::OUTPUT_TEXT));
        self::assertTrue($model->supports(Capability::INPUT_IMAGE));
        self::assertFalse($model->supports(Capability::TOOL_CALLING));
    }

    public function testToolCallingComesFromTheToolsParameter(): void
    {
        $model = $this->platform()->getModelCatalog()->getModel('qwen/qwen4-max');

        self::assertTrue($model->supports(Capability::TOOL_CALLING));
        self::assertTrue($model->supports(Capability::OUTPUT_STRUCTURED));
        self::assertTrue($model->supports(Capability::INPUT_MESSAGES));
    }

    public function testAVariantWithOptionsResolvesToItsBaseModel(): void
    {
        $model = $this->platform()->getModelCatalog()->getModel('qwen/qwen4-max:nitro?temperature=0.2');

        self::assertSame('qwen/qwen4-max:nitro', $model->getName());
        self::assertSame(['temperature' => 0.2], $model->getOptions());
        self::assertTrue($model->supports(Capability::TOOL_CALLING));
    }

    public function testAModelOpenRouterDoesNotListIsNotFound(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->platform()->getModelCatalog()->getModel('example/nowhere');
    }

    public function testTheCatalogueIsFetchedOnceADay(): void
    {
        $clock = new MockClock('2026-11-30 10:00:00');
        $list = $this->list($clock);

        $list->find('qwen/qwen4-max');
        $list->find('qwen/qwen4-max');
        self::assertSame(1, $this->catalogueRequests());

        $clock->sleep(OpenRouterModelList::MAX_AGE);
        self::assertSame('Qwen: Qwen4 Max', $list->find('qwen/qwen4-max')?->name);
        self::assertSame(2, $this->catalogueRequests());
    }

    public function testAFailedRefreshKeepsThePreviousList(): void
    {
        $clock = new MockClock('2026-11-30 10:00:00');
        $list = $this->list($clock);
        $list->find('qwen/qwen4-max');

        $clock->sleep(OpenRouterModelList::MAX_AGE);
        MockOllama::$openRouterModels = null;

        self::assertSame(262144, $list->find('qwen/qwen4-max')?->contextLength);
        self::assertSame(2, $this->catalogueRequests());
    }

    public function testWithoutAnyListTheFailureReachesTheCaller(): void
    {
        MockOllama::$openRouterModels = null;

        $this->expectException(ExceptionInterface::class);

        $this->list(new MockClock())->find('qwen/qwen4-max');
    }

    public function testPricesAndScoreAreReadFromTheCatalogue(): void
    {
        $model = self::getContainer()->get(OpenRouterModelList::class)->find('qwen/qwen4-max');

        self::assertNotNull($model);
        self::assertSame(1.425, $model->pricing->promptPerMillion());
        self::assertSame(4.275, $model->pricing->completionPerMillion());
        self::assertSame(0.07125, $model->pricing->cacheReadPerMillion());
        self::assertSame(42.8, $model->intelligenceIndex);
        self::assertTrue($model->suitsTheTerminal());
        self::assertFalse(self::getContainer()->get(OpenRouterModelList::class)->find('example/video-maker')?->suitsTheTerminal());
    }

    public function testProvidersComeCheapestFirstWithTheirStatistics(): void
    {
        $fixture = MockOllama::OPEN_ROUTER_ENDPOINTS;
        $fixture['qwen/qwen4-max'][1]['latency_last_30m'] = null;
        MockOllama::$openRouterEndpoints = $fixture;
        $endpoints = self::getContainer()->get(OpenRouterModelList::class)->endpoints('qwen/qwen4-max');

        self::assertSame(['alibaba', 'example-cloud'], array_map(static fn (OpenRouterEndpoint $endpoint): string => $endpoint->tag, $endpoints));
        self::assertNull($endpoints[0]->latency(), 'No statistics: null, not a failure.');
        self::assertTrue($endpoints[0]->supports('tools'));
        self::assertSame(812.4, $endpoints[1]->latency());
        self::assertSame(41.6, $endpoints[1]->throughput());
        self::assertSame('fp8', $endpoints[1]->quantization);
        self::assertSame(99.5, $endpoints[1]->uptimeLastDay);
    }

    public function testProvidersAreKeptTenMinutes(): void
    {
        $clock = new MockClock('2026-11-30 10:00:00');
        $list = $this->list($clock);

        $list->endpoints('qwen/qwen4-max');
        $list->endpoints('qwen/qwen4-max');
        self::assertSame(1, $this->endpointRequests());

        $clock->sleep(OpenRouterModelList::ENDPOINTS_MAX_AGE);
        $list->endpoints('qwen/qwen4-max');
        self::assertSame(2, $this->endpointRequests());
    }

    public function testProvidersOfAModelOutsideTheCatalogueAreNeverAskedFor(): void
    {
        // The id comes from the browser and ends up in the URL path.
        try {
            self::getContainer()->get(OpenRouterModelList::class)->endpoints('../../v1/credits');
            self::fail('An id outside the catalogue is refused.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(0, $this->endpointRequests());
    }

    private function platform(): PlatformInterface
    {
        return self::getContainer()->get('ai.platform.openrouter');
    }

    /**
     * The container's list, with a clock the test drives.
     */
    private function list(MockClock $clock): OpenRouterModelList
    {
        $container = self::getContainer();

        return new OpenRouterModelList($container->get(\App\OpenRouter\OpenRouterRateLimitedClient::class), $container->get('openrouter.cache'), $container->get('serializer'), $clock, new NullLogger(), $container->get(\App\OpenRouter\OpenRouterPayloads::class));
    }

    private function catalogueRequests(): int
    {
        return \count(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/models')));
    }

    private function endpointRequests(): int
    {
        return \count(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/endpoints')));
    }
}
