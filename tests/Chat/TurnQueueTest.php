<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\ConversationDeleter;
use App\Chat\LivePublisher;
use App\Chat\OrphanTurnReaper;
use App\Chat\TurnQueue;
use App\Chat\TurnQueuePublisher;
use App\Chat\TurnStopper;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\Tool\SandboxSessions;
use App\User\UserManager;
use App\Voice\TurnSpeech;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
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
            $this->turns()->add($conversation, $this->turn($name), 'Question '.$name);
        }
    }

    public function testEachWaitingTurnKnowsHowManyPassBeforeIt(): void
    {
        self::assertSame(0, $this->queue()->placeOf($this->turn('a')));
        self::assertSame(2, $this->queue()->placeOf($this->turn('c')));

        // A worker takes a: it runs, b and c stay behind it.
        self::assertTrue($this->turns()->claim($this->turn('a')));

        self::assertNull($this->queue()->placeOf($this->turn('a')), 'Taken by a worker: no longer waiting.');
        self::assertSame(1, $this->queue()->placeOf($this->turn('b')), 'The running turn goes first.');
        self::assertSame(2, $this->queue()->placeOf($this->turn('c')));
        self::assertNull($this->queue()->placeOf('0193d1a0-0000-7000-8000-0000000000ff'));
        self::assertSame('En attente : 1 demande passe avant la tienne', self::getContainer()->get(TranslatorInterface::class)->trans('chat.queued', ['ahead' => 1], locale: 'fr'));
    }

    /**
     * Before the turn table, a turn stopped while queued stayed in Messenger's table and kept its place.
     */
    public function testATurnStoppedWhileQueuedLeavesTheQueueAndTheOthersMoveUp(): void
    {
        $stopper = self::getContainer()->get(TurnStopper::class);

        self::assertTrue($stopper->stop($this->conversations['b']));

        self::assertNull($this->queue()->placeOf($this->turn('b')));
        self::assertSame(1, $this->queue()->placeOf($this->turn('c')), 'Only a passes before it now.');
        self::assertFalse($this->turns()->claim($this->turn('b')), 'A worker that picks its message up skips it.');
    }

    public function testDeletingAQueuedConversationMovesTheOthersUp(): void
    {
        $container = self::getContainer();
        $hub = new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->published[] = $update;

            return 'id';
        });
        $deleter = new ConversationDeleter(
            $container->get(ConversationRepository::class),
            $this->turns(),
            $container->get(OrphanTurnReaper::class),
            $container->get(EntityManagerInterface::class),
            $container->get(MessageStoreInterface::class),
            $container->get(Workspace::class),
            $container->get(Filesystem::class),
            $container->get(SandboxSessions::class),
            $container->get(TurnSpeech::class),
            new TurnQueuePublisher($this->queue(), new LivePublisher($hub, new NullLogger())),
        );

        $deleter->delete($this->conversations['b']);

        self::assertSame(1, $this->queue()->placeOf($this->turn('c')));
        self::assertCount(2, $this->published, 'The bubbles of a and c show their place again.');
        self::assertStringContainsString('#turn-'.$this->turn('c'), $this->published[1]->getData());
    }

    public function testWhenAWorkerTakesATurnEveryWaitingBubbleMovesUp(): void
    {
        $hub = new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->published[] = $update;

            return 'id';
        });
        self::assertTrue($this->turns()->claim($this->turn('a')));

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

    private function turns(): TurnRepository
    {
        return self::getContainer()->get(TurnRepository::class);
    }
}
