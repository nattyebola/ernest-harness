<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthTest extends WebTestCase
{
    public function testHealthAnswersWithoutAccountNorSession(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        // The healthcheck runs every 10 s: it must never open a session (no cookie, no file in var/sessions).
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testOnlyGetIsAccepted(): void
    {
        $client = self::createClient();
        $client->request('POST', '/health');

        self::assertResponseStatusCodeSame(405);
    }
}
