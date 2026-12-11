<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The server checks the shape of every field: a free-form root or conversation would be an escape.
 */
#[Group('sandbox')]
final class RequestsTest extends SandboxTestCase
{
    public function testMalformedRequestsAreRefused(): void
    {
        foreach ([
            ['root' => '../etc'],
            ['root' => 'users/1/../2'],
            ['conversation' => '../x'],
            ['command' => ''],
            ['command' => str_repeat('x', 10_001)],
            ['timezone' => 'Mars/Olympus'],
            ['timeout' => 0],
            ['quota_bytes' => -1],
            ['session' => true, 'conversation' => null],
            ['session' => 'yes'],
        ] as $override) {
            $response = $this->client->request('POST', '/bash', ['json' => [...['root' => $this->root, 'conversation' => $this->conversation, 'command' => 'true'], ...$override]]);
            self::assertSame(400, $response->getStatusCode(), (string) json_encode($override));
            // Only a refused command is the model's to fix; the other refusals are mistakes of the harness.
            $expected = \array_key_exists('command', $override) ? 'command_invalid' : null;
            self::assertSame($expected, $response->toArray(false)['code'] ?? null, (string) json_encode($override));
        }
    }

    /**
     * Another container of the sandbox network cannot run a command nor stop a session without the token.
     */
    public function testACallerWithoutTheTokenIsRefused(): void
    {
        $file = $this->scratch.'/written-without-token';
        $body = ['root' => $this->root, 'conversation' => $this->conversation, 'command' => 'touch scratch/written-without-token'];
        foreach ([null, 'Bearer wrong', 'Basic '.base64_encode('a:b')] as $authorization) {
            $client = HttpClient::createForBaseUri($this->url, ['timeout' => 10]);
            $headers = null === $authorization ? [] : ['Authorization' => $authorization];

            self::assertSame(401, $client->request('POST', '/bash', ['json' => $body, 'headers' => $headers])->getStatusCode());
            self::assertSame(401, $client->request('POST', '/session/stop', ['json' => ['conversation' => $this->conversation], 'headers' => $headers])->getStatusCode());
        }
        self::assertFileDoesNotExist($file);
        // The healthcheck stays open, and the token works.
        self::assertSame(200, HttpClient::create()->request('GET', $this->url.'/health')->getStatusCode());
        self::assertSame(0, $this->bash('true')['exit_code']);
    }
}
