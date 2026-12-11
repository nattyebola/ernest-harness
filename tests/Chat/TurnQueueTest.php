<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\LivePublisher;
use App\Chat\TurnProgress;
use App\Chat\TurnQueue;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnStopper;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The queue is read from the turn table, never from Messenger's.
 */
final class TurnQueueTest extends KernelTestCase
{
    use UsesConnectors;

    /** @var list<Update> */
    private array $published = [];

    /** @var array<string, Conversation> */
    private array $conversations = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setLocale('fr');
        $container->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        foreach (['a', 'b', 'c'] as $name) {
            $conversation = new Conversation(Uuid::v7(), $owner, $name, self::ollama());
            $entityManager->persist($conversation);
            $this->conversations[$name] = $conversation;
        }
        $entityManager->flush();
        // Three users each send a question: a, then b, then c.
        foreach ($this->conversations as $name => $conversation) {
            $this->progress()->start($conversation, $this->turn($name), 'Question '.$name);
        }
    }

    public function testEachWaitingTurnKnowsHowManyPassBeforeIt(): void
    {
        self::assertSame(0, $this->queue()->placeOf($this->turn('a'))['ahead'] ?? null);
        self::assertSame(2, $this->queue()->placeOf($this->turn('c'))['ahead'] ?? null);

        // A worker takes a: it runs, b and c stay behind it.
        self::assertTrue($this->progress()->claim($this->turn('a')));

        self::assertNull($this->queue()->placeOf($this->turn('a')), 'Taken by a worker: no longer waiting.');
        self::assertSame(1, $this->queue()->placeOf($this->turn('b'))['ahead'] ?? null, 'The running turn goes first.');
        self::assertSame(2, $this->queue()->placeOf($this->turn('c'))['ahead'] ?? null);
        self::assertNull($this->queue()->placeOf('0193d1a0-0000-7000-8000-0000000000ff'));
    }

    /**
     * A second question of a conversation waits for its first one, and its bubble says so rather than "1 request
     * ahead of yours".
     */
    public function testASecondQuestionKnowsItWaitsForItsOwnConversation(): void
    {
        self::assertTrue($this->progress()->claim($this->turn('a')));
        $this->progress()->start($this->conversations['a'], $this->turn('d'), 'Seconde question a');

        self::assertSame(['ahead' => 1, 'own' => 0], $this->queue()->placeOf($this->turn('b')));
        self::assertSame(['ahead' => 3, 'own' => 1], $this->queue()->placeOf($this->turn('d')), 'a runs, b and c were sent before it.');

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $queued = static fn (int $ahead, int $own): string => $translator->trans('chat.queued', ['ahead' => $ahead, 'own' => $own, 'others' => $ahead - $own], locale: 'fr');
        self::assertSame('En attente : 1 demande passe avant la vôtre', $queued(1, 0));
        self::assertSame('En attente de la fin de votre question précédente', $queued(1, 1));
        self::assertSame('En attente de la fin de votre question précédente et de 2 autres demandes', $queued(3, 1));
        self::assertSame('En attente de la fin de vos 2 questions précédentes et d’une autre demande', $queued(3, 2));
    }

    /**
     * Before the turn table, a turn stopped while queued stayed in Messenger's table and kept its place.
     */
    public function testATurnStoppedWhileQueuedLeavesTheQueueAndTheOthersMoveUp(): void
    {
        $stopper = self::getContainer()->get(TurnStopper::class);

        self::assertTrue($stopper->stop($this->conversations['b']));

        self::assertNull($this->queue()->placeOf($this->turn('b')));
        self::assertSame(1, $this->queue()->placeOf($this->turn('c'))['ahead'] ?? null, 'Only a passes before it now.');
        self::assertFalse($this->progress()->claim($this->turn('b')), 'A worker that picks its message up skips it.');
    }

    public function testWhenAWorkerTakesATurnEveryWaitingBubbleMovesUp(): void
    {
        $hub = new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->published[] = $update;

            return 'id';
        });
        self::assertTrue($this->progress()->claim($this->turn('a')));

        new TurnQueuePublisher($this->queue(), new LivePublisher($hub, new NullLogger()))->started($this->conversations['a'], $this->turn('a'));

        // Each Turn component re-renders its place from TurnQueue (placeOf(), tested above).
        $signalled = [];
        foreach ($this->published as $update) {
            self::assertSame(1, preg_match('/^<turbo-stream action="live_render" targets="#turn-([0-9a-f-]+)">\s*<template><\/template>\s*<\/turbo-stream>$/', $update->getData(), $target));
            $signalled[] = $target[1];
        }
        self::assertSame([$this->turn('a'), $this->turn('b'), $this->turn('c')], $signalled, 'Every affected turn: the taken one ("thinking…"), then each waiting one.');
        $last = end($this->published);
        self::assertSame(['https://harness.local/users/'.$this->conversations['c']->getOwner()->getId().'/conversations/'.$this->conversations['c']->getId()->toRfc4122()], $last->getTopics(), 'Each one only sees its own place.');
    }

    private function turn(string $name): string
    {
        return '0193d1a0-0000-7000-8000-00000000000'.$name;
    }

    private function queue(): TurnQueue
    {
        return self::getContainer()->get(TurnQueue::class);
    }

    private function progress(): TurnProgress
    {
        return self::getContainer()->get(TurnProgress::class);
    }
}
