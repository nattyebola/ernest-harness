<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Chat\TurnProgress;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * With several workers, the turns of a conversation run in the order they were sent (AgentTurnHandler).
 */
final class TurnRepositoryTest extends KernelTestCase
{
    use UsesConnectors;

    private const string FIRST = '0193d1a0-0000-7000-8000-000000000001';
    private const string SECOND = '0193d1a0-0000-7000-8000-000000000002';

    public function testATurnWaitsForTheLiveTurnSentBeforeIt(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('ordre@example.test');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Ordre', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        $progress = $container->get(TurnProgress::class);
        $progress->start($conversation, self::FIRST, 'Première question');
        $progress->start($conversation, self::SECOND, 'Deuxième question');
        $turns = $container->get(TurnRepository::class);

        // Both taken by two workers at once
        self::assertTrue($progress->claim(self::SECOND));
        self::assertTrue($progress->claim(self::FIRST));
        $first = $turns->get(self::FIRST);
        $second = $turns->get(self::SECOND);
        self::assertNotNull($first);
        self::assertNotNull($second);
        $now = new \DateTimeImmutable();

        self::assertTrue($turns->hasLiveTurnBefore($conversation->getId(), self::SECOND, $second->getQueuedAt(), $now->modify('-1 minute')));
        self::assertFalse($turns->hasLiveTurnBefore($conversation->getId(), self::FIRST, $first->getQueuedAt(), $now->modify('-1 minute')));
        // The first one's worker died: nobody waits for it
        self::assertFalse($turns->hasLiveTurnBefore($conversation->getId(), self::SECOND, $second->getQueuedAt(), $now->modify('+1 minute')));
    }
}
