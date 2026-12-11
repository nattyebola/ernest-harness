<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterRateLimitedClient;
use App\OpenRouter\OpenRouterRateLimits;
use App\Tests\MockOllama;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * OpenRouter's rate limit, through the real platform (ai.platform.openrouter) as an agent round calls it: a 429 is
 * waited out and sent again, its limit learned, and the next calls spaced out. The clock is mocked: nothing sleeps.
 */
final class OpenRouterRateLimitedClientTest extends KernelTestCase
{
    private const string NEW_ACCOUNT = 'Rate limit exceeded: new-account-rpm/qwen/qwen4-max-20261115. Rate limit reached: new accounts are limited to 20 requests per minute for this model. Please retry shortly.';

    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', $this->clock = new MockClock('2026-12-01 22:13:44'));
        MockOllama::reset();
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    public function testA429IsWaitedOutAndItsLimitLearned(): void
    {
        MockOllama::$openRouterChat = [self::refusal(self::NEW_ACCOUNT), MockOllama::openRouterAnswer('Bonjour', 0.001)];

        self::assertSame('Bonjour', $this->call()->asText());

        self::assertCount(2, $this->completions(), 'The refused call was sent again.');
        self::assertSame(20, self::getContainer()->get(OpenRouterRateLimits::class)->perMinute('qwen/qwen4-max'));
        self::assertSame((float) OpenRouterRateLimitedClient::DEFAULT_WAIT, $this->waited(), 'No hint in the 429: a minute.');
    }

    public function testAStreamedCallIsSentAgainToo(): void
    {
        // As an agent round calls it: streamed, the 429 arrives before the first event.
        MockOllama::$openRouterChat = [self::refusal(self::NEW_ACCOUNT, ['Retry-After' => '12']), MockOllama::openRouterStream('Bonjour', 0.001)];

        $text = '';
        foreach ($this->call(['stream' => true])->asStream() as $delta) {
            $text .= $delta instanceof TextDelta ? $delta->getText() : '';
        }

        self::assertSame('Bonjour', $text);
        self::assertCount(2, $this->completions());
        self::assertSame(12.0, $this->waited(), 'Retry-After first.');
    }

    public function testTheRetryWaitsForItsSlotWhenThe429AnnouncesLess(): void
    {
        // A real case: a 429 announcing 1.1 s, sent again within the burst and refused a second time.
        MockOllama::$openRouterChat = [self::refusal(self::NEW_ACCOUNT, ['Retry-After' => '1']), MockOllama::openRouterAnswer('Bonjour', 0.001)];

        self::assertSame('Bonjour', $this->call()->asText());

        // 20 a minute: one call every 4 s, from an emptied bucket.
        self::assertEqualsWithDelta(4.0, $this->waited(), 0.5, 'The retry waited for its slot, not the 1 s announced.');
        self::assertCount(2, $this->completions());
    }

    public function testOnceLearnedTheCallsAreSpacedOut(): void
    {
        self::getContainer()->get(OpenRouterRateLimits::class)->learn('qwen/qwen4-max', 20);
        MockOllama::$openRouterChat = array_map(static fn (int $i): string => MockOllama::openRouterAnswer('Réponse '.$i, 0.001), range(1, 3));

        foreach (range(1, 3) as $i) {
            self::assertSame('Réponse '.$i, $this->call()->asText());
        }

        // 20 a minute: a burst of 2, then one call every 4 s (2 + 15 a minute stay under 20).
        self::assertEqualsWithDelta(4.0, $this->waited(), 1.0, 'The third call waited for its slot.');
        self::assertCount(3, $this->completions(), 'No 429: nothing sent twice.');
    }

    public function testPastItsRetriesThe429ReachesSymfonyAi(): void
    {
        MockOllama::$openRouterChat = array_map(static fn (): MockResponse => self::refusal(self::NEW_ACCOUNT, ['Retry-After' => '5']), range(0, OpenRouterRateLimitedClient::MAX_RETRIES));

        try {
            $this->call()->asText();
            self::fail('The last 429 must reach the caller.');
        } catch (RateLimitExceededException $e) {
            self::assertStringContainsString('new-account-rpm', $e->getMessage());
        }
        self::assertCount(1 + OpenRouterRateLimitedClient::MAX_RETRIES, $this->completions());
    }

    public function testAWaitTooLongIsNotWaited(): void
    {
        // A daily cap: an hour to wait, the turn fails at once instead of holding the worker.
        MockOllama::$openRouterChat = [self::refusal('Rate limit exceeded: free-models-per-day.', ['Retry-After' => '3600'])];

        $this->expectException(RateLimitExceededException::class);
        try {
            $this->call()->asText();
        } finally {
            self::assertCount(1, $this->completions());
            self::assertSame(0.0, $this->waited());
            self::assertNull(self::getContainer()->get(OpenRouterRateLimits::class)->perMinute('qwen/qwen4-max'), 'Not a per-minute limit.');
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private static function refusal(string $message, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode(['error' => ['code' => 429, 'message' => $message]], \JSON_THROW_ON_ERROR), ['http_code' => 429, 'response_headers' => $headers + ['content-type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function call(array $options = []): DeferredResult
    {
        /** @var PlatformInterface $platform */
        $platform = self::getContainer()->get('ai.platform.openrouter');

        return $platform->invoke('qwen/qwen4-max', new MessageBag(Message::ofUser('Salut')), $options);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function completions(): array
    {
        return array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/v1/chat/completions')));
    }

    private function waited(): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) new \DateTimeImmutable('2026-12-01 22:13:44')->format('U.u');
    }
}
