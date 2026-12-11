<?php

declare(strict_types=1);

namespace App\Tests\Image;

use App\Image\WikimediaRateLimitedClient;
use App\Image\WikipediaImages;
use App\Tests\MockOllama;
use App\Wikipedia\WikipediaArticles;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

/**
 * Wikimedia's rate limit, as WikipediaImages meets it through the decorated client: requests spaced out by
 * the "wikimedia" bucket, a 429 waited out and sent again. The clock is mocked: nothing sleeps.
 */
final class WikimediaRateLimitedClientTest extends KernelTestCase
{
    private const string START = '2026-12-07 16:20:25';

    private MockClock $clock;

    private FakeWikimedia $wikimedia;

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::START);
        $this->wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Requin-tigre' => ['lead' => 'Requin tigre.jpg']]],
            files: ['Requin tigre.jpg' => FakeWikimedia::photo()],
        );
    }

    public function testTheHarnessLookupsGoThroughIt(): void
    {
        // As the worker looks photos up: WikipediaImages from the container, its scoped client decorated.
        self::bootKernel();
        self::getContainer()->set('clock', $this->clock);
        MockOllama::$wikimedia = $this->wikimedia;
        $this->wikimedia->refusals = 1;
        $this->wikimedia->retryAfter = '2';

        try {
            self::assertNotNull(self::getContainer()->get(WikipediaImages::class)->find('Requin-tigre', 'fr'));
        } finally {
            MockOllama::reset();
        }
        self::assertSame(2.0, $this->waited());
    }

    public function testA429IsWaitedOutAndSentAgain(): void
    {
        $this->wikimedia->refusals = 1;
        $this->wikimedia->retryAfter = '7';

        $found = $this->images()->find('Requin-tigre', 'fr');

        self::assertSame('Requin-tigre', $found?->title);
        self::assertCount(1, $found->photos);
        self::assertSame($this->wikimedia->requests[0], $this->wikimedia->requests[1], 'The refused request was sent again.');
        self::assertSame(7.0, $this->waited(), 'Retry-After first.');
    }

    public function testWithoutRetryAfterTheDefaultWaitIsTaken(): void
    {
        $this->wikimedia->refusals = 1;

        self::assertNotNull($this->images()->find('Requin-tigre', 'fr'));
        self::assertSame((float) WikimediaRateLimitedClient::DEFAULT_WAIT, $this->waited());
    }

    public function testPastItsRetriesThe429ReachesTheCaller(): void
    {
        $this->wikimedia->refusals = 1 + WikimediaRateLimitedClient::MAX_RETRIES;

        try {
            $this->images()->find('Requin-tigre', 'fr');
            self::fail('The last 429 must reach the caller.');
        } catch (ClientExceptionInterface $e) {
            self::assertSame(429, $e->getResponse()->getStatusCode());
        }
        self::assertCount(1 + WikimediaRateLimitedClient::MAX_RETRIES, $this->wikimedia->requests);
    }

    public function testAWaitTooLongIsNotWaited(): void
    {
        $this->wikimedia->refusals = 1;
        $this->wikimedia->retryAfter = (string) (WikimediaRateLimitedClient::MAX_WAIT + 1);

        $this->expectException(ClientExceptionInterface::class);
        try {
            $this->images()->find('Requin-tigre', 'fr');
        } finally {
            self::assertCount(1, $this->wikimedia->requests);
            self::assertSame(0.0, $this->waited(), 'Queued for later instead (BankImagesRequested).');
        }
    }

    public function testRequestsAreSpacedOutPastTheBurst(): void
    {
        // A burst of 2, then 1 a second: a lookup sends 3 requests (article, its files, their photos).
        $this->images(burst: 2, perSecond: 1)->find('Requin-tigre', 'fr');

        self::assertCount(3, $this->wikimedia->requests);
        self::assertEqualsWithDelta(1.0, $this->waited(), 0.1, 'The third request waited for its slot.');
    }

    private function images(int $burst = 5, int $perSecond = 2): WikipediaImages
    {
        $limiter = new RateLimiterFactory(
            ['id' => 'wikimedia', 'policy' => 'token_bucket', 'limit' => $burst, 'rate' => ['interval' => '1 second', 'amount' => $perSecond]],
            new InMemoryStorage(),
        );

        $client = new WikimediaRateLimitedClient(new MockHttpClient($this->wikimedia), $limiter, $this->clock, new NullLogger());

        return new WikipediaImages(new WikipediaArticles($client), $client);
    }

    private function waited(): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) new \DateTimeImmutable(self::START)->format('U.u');
    }
}
