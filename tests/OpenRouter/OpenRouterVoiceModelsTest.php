<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\Model\ConnectorType;
use App\OpenRouter\OpenRouterVoiceModels;
use App\Tests\MockOllama;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class OpenRouterVoiceModelsTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    /** The list is read by every conversation's page: OpenRouter down is asked again every few minutes, not every page. */
    public function testAFailedRefreshKeepsTheListAndWaitsBeforeAskingAgain(): void
    {
        $container = self::getContainer();
        $container->set('clock', $clock = new MockClock('2026-12-04 10:00:00'));
        $models = $container->get(OpenRouterVoiceModels::class);
        self::assertArrayHasKey('mistralai/voxtral-mini-tts-3-0', $models->all(ConnectorType::Speech));

        $clock->sleep(OpenRouterVoiceModels::MAX_AGE + 1);
        MockOllama::$openRouterVoiceModels = null;
        $before = \count(MockOllama::$requests);
        self::assertArrayHasKey('mistralai/voxtral-mini-tts-3-0', $models->all(ConnectorType::Speech), 'The previous list.');
        $asked = \count(MockOllama::$requests) - $before;
        self::assertGreaterThan(0, $asked);

        $before = \count(MockOllama::$requests);
        $models->all(ConnectorType::Speech);
        self::assertCount($before, MockOllama::$requests, 'Not asked again at once.');

        $clock->sleep(OpenRouterVoiceModels::RETRY_AFTER + 1);
        $models->all(ConnectorType::Speech);
        self::assertGreaterThan($before, \count(MockOllama::$requests), 'Asked again a few minutes later.');
    }
}
