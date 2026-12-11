<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\RateLimitNotice;
use PHPUnit\Framework\TestCase;

/**
 * What a 429 from OpenRouter tells: the per-minute limit and the wait, from its headers, its body or its message.
 */
final class RateLimitNoticeTest extends TestCase
{
    private const string NOW = '2026-12-01 22:13:44';

    public function testTheNewAccountLimitIsReadFromItsMessage(): void
    {
        // A body OpenRouter really sent, no header.
        $notice = $this->notice(['error' => ['code' => 429, 'message' => 'Rate limit exceeded: new-account-rpm/qwen/qwen4-max-20261115. Rate limit reached: new accounts are limited to 20 requests per minute for this model. Please retry shortly.']]);

        self::assertSame(20, $notice->perMinute);
        self::assertNull($notice->wait, 'No hint: the caller waits its default.');
    }

    public function testThePerMinuteLimitAndTheResetComeFromTheHeaders(): void
    {
        $reset = new \DateTimeImmutable(self::NOW)->getTimestamp() * 1000 + 12_500;
        $notice = $this->notice(
            ['error' => ['code' => 429, 'message' => 'Rate limit exceeded: free-models-per-min.', 'metadata' => ['limit_source' => 'openrouter_free_tier_per_minute']]],
            ['X-RateLimit-Limit' => '20', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) $reset],
        );

        self::assertSame(20, $notice->perMinute);
        self::assertEqualsWithDelta(12.5, $notice->wait, 0.001);
    }

    public function testTheHeadersMayBeCopiedInTheBody(): void
    {
        $notice = $this->notice(['error' => ['code' => 429, 'message' => 'Rate limit exceeded', 'metadata' => ['limit_source' => 'openrouter_free_tier_per_minute', 'headers' => ['X-RateLimit-Limit' => '16']]]], ['Retry-After' => '7']);

        self::assertSame(16, $notice->perMinute);
        self::assertSame(7.0, $notice->wait, 'Retry-After first.');
    }

    public function testADailyLimitIsNotTakenForAPerMinuteOne(): void
    {
        $notice = $this->notice(['error' => ['code' => 429, 'message' => 'Rate limit exceeded: free-models-per-day.', 'metadata' => ['limit_source' => 'openrouter_free_tier_daily']]], ['X-RateLimit-Limit' => '50']);

        self::assertNull($notice->perMinute);
    }

    public function testABodyThatIsNotJsonTellsNothing(): void
    {
        $notice = RateLimitNotice::from([], 'Too Many Requests', new \DateTimeImmutable(self::NOW));

        self::assertSame([null, null, ''], [$notice->perMinute, $notice->wait, $notice->message]);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function notice(array $body, array $headers = []): RateLimitNotice
    {
        // Header names lower-cased, as Symfony's HttpClient gives them.
        $lists = array_map(static fn (string $value): array => [$value], array_change_key_case($headers));

        return RateLimitNotice::from($lists, json_encode($body, \JSON_THROW_ON_ERROR), new \DateTimeImmutable(self::NOW));
    }
}
