<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The application reaches PostgreSQL through its own role, never as a superuser:
 * an SQL injection would otherwise have every right on the server (COPY … PROGRAM, the other databases).
 * The role is set by postgres/initdb/10-harness-role.sh.
 */
final class DatabaseRoleTest extends KernelTestCase
{
    public function testTheApplicationRoleIsNeitherSuperuserNorAbleToCreateRoles(): void
    {
        $role = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT rolsuper, rolcreaterole, rolcreatedb, rolbypassrls FROM pg_roles WHERE rolname = current_user',
        );

        self::assertSame(
            // CREATEDB: the test databases are dropped and created again by the role itself (TestDatabase).
            ['rolsuper' => false, 'rolcreaterole' => false, 'rolcreatedb' => true, 'rolbypassrls' => false],
            $role,
        );
    }

    public function testTheApplicationRoleOwnsItsDatabase(): void
    {
        $connection = self::getContainer()->get(Connection::class);

        self::assertSame(
            $connection->fetchOne('SELECT current_user'),
            $connection->fetchOne('SELECT datdba::regrole::text FROM pg_database WHERE datname = current_database()'),
        );
    }
}
