<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Chat\ChoiceAnswers;
use App\Chat\TurnFailure;
use App\Chat\TurnStatus;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * One turn queued or running per conversation (index turn_one_active); every change is conditional on the status.
 */
final class TurnRepositoryTest extends KernelTestCase
{
    use UsesConnectors;

    private const string FIRST = '0193d1a0-0000-7000-8000-000000000001';
    private const string SECOND = '0193d1a0-0000-7000-8000-000000000002';

    public function testAConversationHasOneActiveTurnAtMost(): void
    {
        $turns = self::getContainer()->get(TurnRepository::class);
        [$conversation, $other] = $this->conversations();

        self::assertTrue($turns->add($conversation, self::FIRST, 'Première question'));
        self::assertFalse($turns->add($conversation, self::SECOND, 'Deuxième question'), 'The first one is queued.');
        self::assertTrue($turns->add($other, '0193d1a0-0000-7000-8000-000000000003', 'Ailleurs'), 'Another conversation is free.');
        self::assertTrue($turns->claim(self::FIRST));
        self::assertFalse($turns->add($conversation, self::SECOND, 'Deuxième question'), 'It runs.');
        self::assertSame(self::FIRST, $turns->active($conversation->getId())?->getId());

        self::assertTrue($turns->finish(self::FIRST, TurnStatus::Finished));
        self::assertNull($turns->active($conversation->getId()));
        self::assertTrue($turns->add($conversation, self::SECOND, 'Deuxième question'), 'It ended.');
    }

    public function testTheQuestionKeepsWhatGoesWithIt(): void
    {
        $turns = self::getContainer()->get(TurnRepository::class);
        [$conversation, $other] = $this->conversations();
        $answers = new ChoiceAnswers('019a0000-0000-7000-8000-000000000001', [['chosen' => [1], 'other' => 'or “both”']]);

        $turns->add($conversation, self::FIRST, '1. Non', $answers, ['scratch/cours.jpg']);
        $turns->add($other, self::SECOND, 'Bonjour');

        $turn = $turns->get(self::FIRST);
        self::assertSame('1. Non', $turn?->getQuestion());
        self::assertEquals($answers, $turn->getAnswers());
        self::assertSame(['scratch/cours.jpg'], $turn->getAttachments());
        $other = $turns->get(self::SECOND);
        self::assertNotNull($other);
        self::assertNull($other->getAnswers());
        self::assertSame([], $other->getAttachments());
    }

    /**
     * What the worker asks while it runs a turn: one answer, the kind of stop or null.
     */
    public function testAWorkerReadsWhyItMustStop(): void
    {
        $turns = self::getContainer()->get(TurnRepository::class);
        [$conversation] = $this->conversations();
        $turns->add($conversation, self::FIRST, 'Bonjour');
        $turns->claim(self::FIRST);
        self::assertNull($turns->stopKind(self::FIRST));

        $turns->requestStop(self::FIRST, TurnFailure::MODEL_OFF);
        $turns->requestStop(self::FIRST, TurnFailure::STOPPED);
        self::assertSame(TurnFailure::MODEL_OFF, $turns->stopKind(self::FIRST), 'The first one asked is kept.');

        $turns->finish(self::FIRST, TurnStatus::Failed, TurnFailure::FAILED);
        self::assertSame([TurnFailure::FAILED, TurnFailure::FAILED], array_map($turns->stopKind(...), [self::FIRST, self::SECOND]), 'Ended without its worker (OrphanTurnReaper), or gone with its conversation.');
    }

    /**
     * @return array{Conversation, Conversation}
     */
    private function conversations(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('tours@example.test');
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $connector = self::ollama();
        $conversations = [new Conversation(Uuid::v7(), $owner, 'Une', $connector), new Conversation(Uuid::v7(), $owner, 'Deux', $connector)];
        array_walk($conversations, $entityManager->persist(...));
        $entityManager->flush();

        return $conversations;
    }
}
