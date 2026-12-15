<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\LivePublisher;
use App\Chat\LiveTurnObserver;
use App\Chat\TurnProgress;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * While the model writes, only the text being written re-renders (TurnAnswer), not the whole turn, whose
 * render costs its size. The turn re-renders at the first text of each model call (its bubble may not exist yet).
 */
final class LiveTurnObserverTest extends KernelTestCase
{
    use UsesConnectors;

    /** @var list<string> targets of each signal */
    private array $signals = [];

    private function observer(MockClock $clock): LiveTurnObserver
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.test');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
        $entityManager->persist($conversation);
        $entityManager->flush();

        $progress = $container->get(TurnProgress::class);
        $turns = $container->get(TurnRepository::class);
        $turns->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Bonjour');
        $turns->claim('0193d1a0-0000-7000-8000-000000000001');
        $turns->begin('0193d1a0-0000-7000-8000-000000000001', 0);
        $live = new LivePublisher(new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update): string {
            self::assertSame(1, preg_match('/targets="([^"]*)"/', $update->getData(), $match));
            $this->signals[] = $match[1];

            return 'id';
        }), new NullLogger());

        return new LiveTurnObserver($conversation, '0193d1a0-0000-7000-8000-000000000001', $progress, $turns, $live, static function (): void {}, $clock);
    }

    public function testOnlyTheFirstTextOfAModelCallReRendersTheWholeTurn(): void
    {
        $clock = new MockClock();
        $observer = $this->observer($clock);
        $progress = self::getContainer()->get(TurnProgress::class);

        $observer->beforeModelCall();
        $observer->text('Je ', false);
        $clock->sleep(0.3);
        $observer->text('Je regarde', false);
        $clock->sleep(0.3);
        $observer->text('Je regarde les fichiers.', false);
        self::assertSame('Je regarde les fichiers.', $progress->state('0193d1a0-0000-7000-8000-000000000001')?->text, 'Each tick still writes the text for TurnAnswer.');

        // A tool round: the history is saved, the next model call writes a new text.
        $observer->beforeModelCall();
        $observer->text('Voilà', false);
        $observer->text('Voilà le total.', true);

        self::assertSame([
            '#turn-0193d1a0-0000-7000-8000-000000000001, #turn-answer-0193d1a0-0000-7000-8000-000000000001, #context-status, #files-button, #file-manager',
            '#turn-0193d1a0-0000-7000-8000-000000000001, #turn-answer-0193d1a0-0000-7000-8000-000000000001',
            '#turn-answer-0193d1a0-0000-7000-8000-000000000001',
            '#turn-answer-0193d1a0-0000-7000-8000-000000000001',
            '#turn-0193d1a0-0000-7000-8000-000000000001, #turn-answer-0193d1a0-0000-7000-8000-000000000001, #context-status, #files-button, #file-manager',
            '#turn-0193d1a0-0000-7000-8000-000000000001, #turn-answer-0193d1a0-0000-7000-8000-000000000001',
            '#turn-answer-0193d1a0-0000-7000-8000-000000000001',
        ], $this->signals);
    }
}
