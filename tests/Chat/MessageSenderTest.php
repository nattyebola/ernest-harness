<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Attachment\PhotoReducer;
use App\Chat\MessageSender;
use App\Chat\TurnProgress;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ModelCallRepository;
use App\Repository\TurnRepository;
use App\Sharing\Sharing;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Workspace\WorkspaceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A turn's row and its Messenger message are written together: a turn queued without a message would never
 * be taken by a worker, and its conversation would stay busy for good.
 */
final class MessageSenderTest extends KernelTestCase
{
    use UsesConnectors;

    public function testAFailedDispatchLeavesNoQueuedTurn(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.test');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();
        $sender = new MessageSender(
            $container->get('limiter.chat_turns'),
            $container->get(WorkspaceFiles::class),
            $container->get(TranslatorInterface::class),
            $entityManager,
            $container->get(TurnProgress::class),
            // The database refusing the message, as the Doctrine transport reports it.
            new class implements MessageBusInterface {
                public function dispatch(object $message, array $stamps = []): Envelope
                {
                    throw new TransportException('Connection refused.');
                }
            },
            $container->get(Sharing::class),
            $container->get(ModelCallRepository::class),
            $container->get(PhotoReducer::class),
        );

        // The page must say the message was not sent.
        $this->expectException(TransportException::class);
        try {
            $sender->send($conversation, 'Bonjour');
        } finally {
            self::assertNull($container->get(TurnRepository::class)->latest($conversation->getId()), 'No turn waits for a message that does not exist.');
            self::assertSame([], $container->get(TurnProgress::class)->active($conversation->getId()));
        }
    }
}
