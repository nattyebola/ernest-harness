<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Model\OllamaStrictContextClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OllamaStrictContextClientTest extends TestCase
{
    public function testChatRequestsRefuseToTruncateOrShiftTheContext(): void
    {
        $bodies = [];
        $client = new OllamaStrictContextClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[$url] = $options['body'];

            return new MockResponse('{}');
        }, 'http://ollama:11434'));

        $client->request('POST', '/api/chat', ['body' => '{"model":"qwen3:14b","options":{"num_predict":4096},"messages":[]}']);
        $client->withOptions(['timeout' => 5])->request('POST', '/api/show', ['body' => '{"model":"qwen3:14b"}']);

        $chat = $bodies['http://ollama:11434/api/chat'] ?? null;
        self::assertIsString($chat);
        self::assertSame(
            ['truncate' => false, 'shift' => false, 'model' => 'qwen3:14b', 'options' => ['num_predict' => 4096], 'messages' => []],
            json_decode($chat, true),
            'At the top level of the body: in "options", Ollama ignores them.',
        );
        self::assertSame('{"model":"qwen3:14b"}', $bodies['http://ollama:11434/api/show'], 'The other routes are not touched.');
    }
}
