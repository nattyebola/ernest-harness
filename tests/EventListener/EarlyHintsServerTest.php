<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Against the running server (FrankenPHP, `http://php:8080`), since the CLI sends no 103: PHP copies a 103's headers
 * into the final response, and Chrome would then read the modulepreload links before the import map, so that no
 * module would run on a full page load. The hints belong to the 103 only (EarlyHintsListener). Skipped when the server
 * does not answer.
 */
final class EarlyHintsServerTest extends TestCase
{
    public function testTheFinalResponseCarriesNoModulePreload(): void
    {
        try {
            $response = HttpClient::create()->request('GET', 'http://php:8080/login', [
                'headers' => ['Sec-Fetch-Dest' => 'document'],
                'timeout' => 5,
            ]);
            $status = $response->getStatusCode();
        } catch (TransportException) {
            self::markTestSkipped('Server unreachable (http://php:8080).');
        }

        self::assertSame(200, $status);
        // The client gives the final response's headers only, never the 103's.
        $links = implode(',', $response->getHeaders()['link'] ?? []);
        self::assertStringNotContainsString('modulepreload', $links);
        self::assertStringNotContainsString('bootswatch', $links, 'The theme is announced by the 103 only.');
    }
}
