<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Attachment\PhotoReducer;
use App\Chat\ConversationBusyException;
use App\Chat\LivePublisher;
use App\Chat\MessageSender;
use App\Chat\OrphanTurnReaper;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\ConversationRepository;
use App\Repository\ModelCallRepository;
use App\Repository\TurnRepository;
use App\Sharing\Sharing;
use App\Tests\Isolation\TestFiles;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * All or nothing: a message not sent leaves neither a turn no worker would ever take (its conversation busy for good),
 * nor an empty conversation, nor its files.
 */
final class MessageSenderTest extends KernelTestCase
{
    use UsesConnectors;

    private User $owner;

    private string $connector;

    /** @var list<string> what each signal found: its stream and the number of turns then in the database */
    private array $signals = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->owner = new User();
        $this->owner->setEmail('marie@example.test');
        $container->get(UserManager::class)->changePassword($this->owner, 'un-mot-de-passe-solide');
        $this->connector = self::ollama();
        $container->get(EntityManagerInterface::class)->persist($this->owner);
        $container->get(EntityManagerInterface::class)->flush();
    }

    public function testAFailedFirstMessageLeavesNothingBehind(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $spoken = new ModelCall(new \DateTimeImmutable(), 'voxtral', 0.001, $this->owner->getId(), kind: ModelCallKind::Transcription);
        $entityManager->persist($spoken);
        $entityManager->flush();
        // The database refusing the message, as the Doctrine transport reports it.
        $sender = $this->sender(new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new TransportException('Connection refused.');
            }
        });
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Bonjour', $this->connector);

        // The page must say the message was not sent.
        $this->expectException(TransportException::class);
        try {
            $sender->send($conversation, 'Bonjour', [$this->upload()], [(int) $spoken->getId()]);
        } finally {
            $entityManager->clear();
            self::assertSame([], $container->get(ConversationRepository::class)->findAll(), 'No empty conversation in the list.');
            self::assertSame([], $container->get(TurnRepository::class)->findAll(), 'No turn waits for a message that does not exist.');
            self::assertNull($container->get(ModelCallRepository::class)->find($spoken->getId())?->getTurnId(), 'Its cost goes with the next send.');
            self::assertFileDoesNotExist($this->scratch($conversation).'/notes.txt');
            self::assertSame([], $this->signals, 'Nothing to show.');
        }
    }

    /**
     * Sent from another tab since the page asked refusal(): the constraint decides, and what was there stays.
     */
    public function testAMessageSentMeanwhileRefusesThisOneOnly(): void
    {
        $container = self::getContainer();
        $sender = $container->get(MessageSender::class);
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Bonjour', $this->connector);
        $sender->send($conversation, 'Le premier', [$this->upload()]);
        $conversation->changeConnector(self::openRouter());

        try {
            $sender->send($conversation, 'Le second', [$this->upload()]);
            self::fail('The conversation is busy.');
        } catch (ConversationBusyException) {
        }

        self::assertCount(1, $container->get(TurnRepository::class)->findAll());
        self::assertQueuedMessageCount(1, 'async', AgentTurn::class);
        self::assertSame($this->connector, $conversation->getConnector(), 'The model chosen with the second message is not kept.');
        self::assertFileExists($this->scratch($conversation).'/notes.txt');
        self::assertFileDoesNotExist($this->scratch($conversation).'/notes-2.txt', 'The second one\'s file.');
        self::assertTrue($container->get(EntityManagerInterface::class)->isOpen(), 'The page is rendered after it.');
        self::assertSame(MessageSender::BUSY, $sender->refusal($this->owner, $this->connector, $conversation));
    }

    /**
     * The conversation open in another tab or on the phone: it re-renders, so shows the question and blocks its composer.
     */
    public function testTheOtherPagesOfTheConversationLearnOfTheMessage(): void
    {
        $sender = $this->sender(self::getContainer()->get(MessageBusInterface::class));
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Bonjour', $this->connector);

        $sender->send($conversation, 'Le premier');
        try {
            $sender->send($conversation, 'Le second');
            self::fail('The conversation is busy.');
        } catch (ConversationBusyException) {
        }

        self::assertCount(1, $this->signals, 'A refused message changes nothing.');
        self::assertStringContainsString('action="live_render" targets="#conversation"', $this->signals[0]);
        self::assertStringEndsWith('turns: 1', $this->signals[0], 'Sent once the turn is there to be read.');
    }

    private function sender(MessageBusInterface $bus): MessageSender
    {
        $container = self::getContainer();
        $turns = $container->get(TurnRepository::class);
        $hub = new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update) use ($turns): string {
            $this->signals[] = $update->getData().' turns: '.$turns->count();

            return 'id';
        });

        return new MessageSender(
            $container->get('limiter.chat_turns'),
            $container->get(WorkspaceFiles::class),
            $container->get(TranslatorInterface::class),
            $container->get(EntityManagerInterface::class),
            $turns,
            $container->get(OrphanTurnReaper::class),
            $bus,
            new LivePublisher($hub, new NullLogger()),
            $container->get(Sharing::class),
            $container->get(ModelCallRepository::class),
            $container->get(PhotoReducer::class),
            new NullLogger(),
        );
    }

    private function upload(): UploadedFile
    {
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        new Filesystem()->dumpFile($path, 'Le volcan crache de la lave.');

        return new UploadedFile($path, 'notes.txt', null, null, true);
    }

    private function scratch(Conversation $conversation): string
    {
        return self::getContainer()->get(Workspace::class)->conversationDirectoryOf($this->owner, $conversation->getId());
    }
}
