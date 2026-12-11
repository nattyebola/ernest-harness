<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

use function Symfony\Component\String\u;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    /** The JSON list a role query looks for in the roles column (jsonb containment). */
    private const string ADMIN_ROLE = '["ROLE_ADMIN"]';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => u($email)->trim()->lower()->toString()]);
    }

    public function countAdmins(): int
    {
        // Roles are a JSON list: jsonb containment (a LIKE on the json column is refused by PostgreSQL). DBAL rather than
        // DQL, which has no JSON operator.
        $count = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM "user" WHERE roles::jsonb @> :role',
            ['role' => self::ADMIN_ROLE],
        );
        \assert(\is_int($count));

        return $count;
    }

    /**
     * Whether the account is an administrator in the database, whatever its entity holds now (a form may have changed it).
     */
    public function isStoredAdmin(int $id): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM "user" WHERE id = :id AND roles::jsonb @> :role',
            ['id' => $id, 'role' => self::ADMIN_ROLE],
        );
    }

    /**
     * Called by Symfony at login when the hashing algorithm has changed: the hash is updated without intervention.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }
}
