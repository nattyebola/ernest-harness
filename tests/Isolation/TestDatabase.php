<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * The PostgreSQL database of this test process: "app_test<ParaTest token>" (dbname_suffix, config/packages/doctrine.yaml),
 * migrated once and kept between runs. Each test runs in a transaction rolled back at its end (dama/doctrine-test-bundle):
 * nothing a test writes stays, so the database never needs a reset.
 *
 * Built again when the migrations change: their hash is the database's comment, written once they all ran (a database
 * left half-migrated has none). synchronous_commit is off for these databases only: a test database lost in a crash is
 * simply built again.
 */
final class TestDatabase
{
    public static function prepare(): void
    {
        $project = \dirname(__DIR__, 2);
        $hash = hash_init('xxh128');
        foreach (new Finder()->files()->in($project.'/migrations')->depth(0)->name('*.php')->sortByName() as $migration) {
            hash_update_file($hash, $migration->getPathname());
        }
        $hash = hash_final($hash);

        $params = self::connectionParams();
        $name = $params['dbname'];
        $server = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'dbname' => 'postgres'] + $params);
        try {
            $comment = $server->fetchOne("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = ?", [$name]);
            if ($comment === $hash) {
                return;
            }

            $quoted = $server->quoteSingleIdentifier($name);
            $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', $quoted));
            $server->executeStatement(\sprintf('CREATE DATABASE %s', $quoted));
            $server->executeStatement(\sprintf('ALTER DATABASE %s SET synchronous_commit = off', $quoted));
            self::migrate($project);
            $server->executeStatement(\sprintf('COMMENT ON DATABASE %s IS %s', $quoted, $server->quote($hash)));
        } finally {
            $server->close();
        }
    }

    /**
     * The test connection's parameters, as the bundle builds them (database name with its suffix), without connecting.
     *
     * @return array{host: string, port: int, user: string, password: string, dbname: string}
     */
    private static function connectionParams(): array
    {
        // Debug as the tests' kernels (KernelTestCase): a container compiled before a change is built again.
        $kernel = new Kernel('test', (bool) ($_SERVER['APP_DEBUG'] ?? true));
        $kernel->boot();
        try {
            $connection = $kernel->getContainer()->get('doctrine')->getConnection();
            \assert($connection instanceof Connection);
            $params = $connection->getParams();
        } finally {
            $kernel->shutdown();
        }

        $host = $params['host'] ?? null;
        $port = $params['port'] ?? null;
        $user = $params['user'] ?? null;
        $password = $params['password'] ?? null;
        $dbname = $params['dbname'] ?? null;
        if (!\is_string($host) || !\is_int($port) || !\is_string($user) || !\is_string($password) || !\is_string($dbname)) {
            throw new \LogicException('The test connection lacks a host, port, user, password or database name.');
        }

        return ['host' => $host, 'port' => $port, 'user' => $user, 'password' => $password, 'dbname' => $dbname];
    }

    private static function migrate(string $project): void
    {
        $process = new Process(
            [\PHP_BINARY, $project.'/bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--env=test', '-q'],
            $project,
            timeout: null,
        );
        $process->run(static function (string $type, string $output): void {
            fwrite(\STDERR, $output);
        });
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('The migrations of the test database failed.');
        }
    }
}
