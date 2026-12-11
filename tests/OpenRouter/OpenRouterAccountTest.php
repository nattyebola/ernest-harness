<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterAccount;
use App\Tests\MockOllama;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The account's balance, read with the ordinary API key (GET /api/v1/credits and /api/v1/key), kept 5 minutes.
 */
final class OpenRouterAccountTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    public function testTheBalanceComesFromTheCreditsAndTheKey(): void
    {
        $balance = $this->account(new MockClock())->balance();

        self::assertNotNull($balance);
        self::assertEqualsWithDelta(9.6, $balance->remaining(), 1e-9);
        self::assertSame(0.25, $balance->keyMonthlyUsage);
        self::assertSame(100.0, $balance->keyLimit);
        self::assertSame(99.6, $balance->keyLimitRemaining);
    }

    public function testTheBalanceIsKeptFiveMinutesUnlessForgotten(): void
    {
        $clock = new MockClock('2026-11-30 10:00:00');
        $account = $this->account($clock);

        $account->balance();
        $account->balance();
        self::assertSame(1, $this->creditRequests());

        $account->forget();
        $account->balance();
        self::assertSame(2, $this->creditRequests());

        $clock->sleep(OpenRouterAccount::MAX_AGE);
        $account->balance();
        self::assertSame(3, $this->creditRequests());
    }

    public function testWithoutAnApiKeyThereIsNoBalance(): void
    {
        // The test environment has a fake key (phpunit.dist.xml): an account without one, built here.
        $container = self::getContainer();
        $keyless = new OpenRouterAccount($container->get(\App\OpenRouter\OpenRouterRateLimitedClient::class), $container->get('openrouter.cache'), new MockClock(), $container->get(\App\OpenRouter\OpenRouterPayloads::class), '');
        self::assertNull($keyless->balance());
        self::assertSame(0, $this->creditRequests());
    }

    private function account(MockClock $clock): OpenRouterAccount
    {
        $container = self::getContainer();

        return new OpenRouterAccount($container->get(\App\OpenRouter\OpenRouterRateLimitedClient::class), $container->get('openrouter.cache'), $clock, $container->get(\App\OpenRouter\OpenRouterPayloads::class), 'test-key');
    }

    private function creditRequests(): int
    {
        return \count(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/credits')));
    }
}
