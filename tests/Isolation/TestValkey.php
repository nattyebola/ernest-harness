<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Gives every test an empty Valkey: the cache pools and the locks the application keeps there.
 *
 * Each ParaTest process has its own Valkey database (VALKEY_ADDRESS in .env.test: the TEST_TOKEN-th), emptied before each
 * test (TestValkeyExtension), so tests share nothing there and run in parallel and in any order. The database 0 is
 * the application's, never touched.
 */
final class TestValkey
{
    private static ?\Redis $connection = null;

    /**
     * The connection to the process's database, as the application's (same URL as app.valkey_url): a key read or
     * written here is the one the cache pools and the lock store see.
     */
    public static function connection(): \Redis
    {
        if (!self::$connection instanceof \Redis) {
            $address = $_SERVER['VALKEY_ADDRESS'] ?? null;
            if (!\is_string($address) || !preg_match('#/([1-9]|1[0-5])$#', $address)) {
                throw new \LogicException('VALKEY_ADDRESS must name a test database (1 to 15) of Valkey, see .env.test.');
            }
            // The application's password file (VALKEY_PASSWORD_FILE in .env, a Compose secret): same value as app.valkey_url.
            $passwordFile = $_SERVER['VALKEY_PASSWORD_FILE'] ?? null;
            $password = \is_string($passwordFile) ? trim(new Filesystem()->readFile($passwordFile)) : '';
            $connection = RedisAdapter::createConnection('valkey://'.$password.'@'.$address);
            \assert($connection instanceof \Redis);
            self::$connection = $connection;
        }

        return self::$connection;
    }

    public static function empty(): void
    {
        self::connection()->flushDB();
    }
}
