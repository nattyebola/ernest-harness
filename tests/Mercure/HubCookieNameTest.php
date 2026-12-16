<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mercure\HubInterface;

/**
 * The cookie mercure-bundle sets and the one the hub reads are configured apart: under two names, every subscription
 * answers 401 and nothing arrives live, in the mode concerned only.
 */
final class HubCookieNameTest extends KernelTestCase
{
    #[TestWith([false, '__Secure-mercure_access_token', 'frankenphp/Caddyfile', '/^\s*cookie_name \{\$MERCURE_COOKIE_NAME:(\S+)\}$/m'], 'production: the default of the Caddyfile')]
    #[TestWith([true, 'mercure_access_token', 'compose.override.yaml', '/^\s*MERCURE_COOKIE_NAME: (\S+)$/m'], 'development: the variable of the php container')]
    public function testTheHubReadsTheCookieTheApplicationSets(bool $debug, string $expected, string $file, string $pattern): void
    {
        self::bootKernel(['debug' => $debug]);
        self::assertSame($expected, self::getContainer()->get(HubInterface::class)->getCookieName());

        self::assertSame(1, preg_match($pattern, new Filesystem()->readFile(__DIR__.'/../../'.$file), $matches));
        self::assertSame($expected, $matches[1]);
    }
}
