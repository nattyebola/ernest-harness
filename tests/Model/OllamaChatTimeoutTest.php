<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Tests\MockOllama;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Safety net against a model that does not stop: every call of the Ollama platform has a maximum duration.
 * Whether max_duration actually cuts a stream is HttpClient's business; here we check the wiring.
 *
 * And the inactivity timeouts: a model that thinks long before its first chunk, and the sandbox (php -S), send nothing
 * until they are done, so a short idle timeout fails a long thought or a long command that would have succeeded.
 */
final class OllamaChatTimeoutTest extends KernelTestCase
{
    public function testEveryCallToTheLocalModelHasAMaximumDuration(): void
    {
        MockOllama::reset();
        $platform = self::getContainer()->get('ai.platform.ollama');

        try {
            $platform->invoke('qwen3:14b', 'Bonjour')->asText();
        } catch (\Throwable) {
            // Ollama's fake response ('{}') describes no model: only the request sent matters to us.
        }

        self::assertNotEmpty(MockOllama::$requests);
        foreach (MockOllama::$requests as $request) {
            self::assertStringStartsWith('http://ollama:11434/', $request['url']);
            self::assertEquals(300, $request['max_duration'], $request['url']);
            self::assertEquals(300, $request['timeout'], $request['url']);
        }
    }

    public function testTheSandboxClientWaitsAsLongAsTheLongestCommand(): void
    {
        MockOllama::reset();
        $client = self::getContainer()->get('sandbox.client');
        $client->request('POST', '/bash', ['json' => []])->getStatusCode();

        self::assertCount(1, MockOllama::$requests);
        // A command may wait 40 s for the jail then run 30 s without the sandbox sending a single byte.
        self::assertEquals(90, MockOllama::$requests[0]['timeout']);
        self::assertEquals(90, MockOllama::$requests[0]['max_duration']);
    }
}
