<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenRouterAudioClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenRouterAudioClientTest extends TestCase
{
    /**
     * @return array{float, float} max_duration and timeout of the request as sent
     */
    private function sent(string $url): array
    {
        $response = new MockResponse('{}');
        $client = new OpenRouterAudioClient(new MockHttpClient($response, 'https://openrouter.ai/api/'));

        $client->request('POST', $url, ['max_duration' => 300, 'timeout' => 300])->getContent();

        $options = $response->getRequestOptions();
        self::assertIsFloat($options['max_duration']);
        self::assertIsFloat($options['timeout']);

        return [$options['max_duration'], $options['timeout']];
    }

    public function testAudioCallsEndBeforePhpCutsTheWebRequest(): void
    {
        // The bridge's speech client gives a full URL, ours for transcription one relative to the base URI.
        self::assertSame([OpenRouterAudioClient::MAX_DURATION, OpenRouterAudioClient::IDLE_TIMEOUT], $this->sent('https://openrouter.ai/api/v1/audio/speech'));
        self::assertSame([OpenRouterAudioClient::MAX_DURATION, OpenRouterAudioClient::IDLE_TIMEOUT], $this->sent('v1/audio/transcriptions'));
    }

    public function testOtherCallsKeepTheWorkersBounds(): void
    {
        self::assertSame([300.0, 300.0], $this->sent('https://openrouter.ai/api/v1/chat/completions'));
        self::assertSame([300.0, 300.0], $this->sent('https://openrouter.ai/api/v1/audio/speech/elsewhere'));
    }
}
