<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\BankImage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Image\BankImages;
use App\Message\BankImagesRequested;
use App\MessageHandler\BankImagesHandler;
use App\Repository\BankImageRepository;
use App\Tests\CapturesLiveSignals;
use App\Tests\Image\FakeWikimedia;
use App\Tests\Isolation\TestValkey;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * The photos a turn could not get, looked up again later: found, the page is told; still refused, asked
 * again later, up to BankImagesRequested::MAX_ATTEMPTS.
 */
final class BankImagesHandlerTest extends KernelTestCase
{
    use CapturesLiveSignals;
    use UsesConnectors;

    private EntityManagerInterface $entityManager;

    private FakeWikimedia $wikimedia;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        MockOllama::$wikimedia = $this->wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Requin-tigre' => ['lead' => 'Requin tigre.jpg'], 'Requin bleu' => ['lead' => 'Requin bleu.jpg']]],
            files: ['Requin tigre.jpg' => FakeWikimedia::photo(), 'Requin bleu.jpg' => FakeWikimedia::photo()],
        );
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    private function conversation(): Conversation
    {
        $owner = new User();
        $owner->setEmail('requins@example.test');
        $owner->setLocale('fr');
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $this->entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Requins', self::openRouter());
        $this->entityManager->persist($conversation);
        $this->entityManager->flush();

        return $conversation;
    }

    /**
     * @return list<Envelope>
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.background');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter($transport->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof BankImagesRequested));
    }

    public function testThePhotosFoundAreShownOnThePage(): void
    {
        $conversation = $this->conversation();

        self::getContainer()->get(BankImagesHandler::class)(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin-tigre', 'Requin bleu']));

        $photos = self::getContainer()->get(BankImageRepository::class);
        self::assertSame('Requin-tigre', $photos->ofSubject('Requin-tigre', 'fr')?->getTitle());
        self::assertSame('Requin bleu', $photos->ofSubject('Requin bleu', 'fr')?->getTitle());
        self::assertSame(['#conversation'], $this->liveTargets($conversation));
        self::assertSame([], $this->queued());
    }

    public function testThoseStillRefusedAreAskedAgainLater(): void
    {
        $conversation = $this->conversation();
        // Requin-tigre found by an earlier lookup, then Wikimedia unreachable for Requin bleu.
        $handler = self::getContainer()->get(BankImagesHandler::class);
        $handler(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin-tigre']));
        $this->wikimedia->down = true;

        $handler(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin-tigre', 'Requin bleu'], 2));

        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertEquals(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin bleu'], 3), $queued[0]->getMessage());
        self::assertSame(3 * BankImagesRequested::DELAY_MS, $queued[0]->last(DelayStamp::class)?->getDelay(), 'Each time later.');
        // Requin-tigre known meanwhile (here by the first lookup, else by another turn): the page shows it, told again.
        self::assertSame(['#conversation', '#conversation'], $this->liveTargets($conversation));
    }

    public function testAfterTheLastAttemptTheyStayPending(): void
    {
        $conversation = $this->conversation();
        $this->wikimedia->down = true;

        self::getContainer()->get(BankImagesHandler::class)(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin bleu'], BankImagesRequested::MAX_ATTEMPTS));

        self::assertSame([], $this->queued());
        self::assertSame([], $this->liveTargets($conversation));
        self::assertNull(self::getContainer()->get(BankImageRepository::class)->ofSubject('Requin bleu', 'fr'));
    }

    /**
     * Wikimedia's waits outlasted the subject's lock, and another worker took it meanwhile: the photos found are not
     * stored over its row (a unique key violation would close the EntityManager), the subject is looked up again later.
     */
    public function testASubjectWhoseLockWasLostMeanwhileIsNotStored(): void
    {
        $conversation = $this->conversation();
        $locks = self::getContainer()->get(LockFactory::class);
        $resource = 'bank-image-'.BankImage::keyOf('Requin bleu', 'fr');
        $other = null;
        $this->wikimedia->onRequest = static function () use ($resource, $locks, &$other): void {
            if (null === $other) {
                // The lock expired (its key gone from Valkey), then the other worker acquired it.
                TestValkey::connection()->del($resource);
                $other = $locks->createLock($resource, 300.0);
                self::assertTrue($other->acquire());
            }
        };

        self::getContainer()->get(BankImagesHandler::class)(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin bleu']));

        self::assertNull(self::getContainer()->get(BankImageRepository::class)->ofSubject('Requin bleu', 'fr'));
        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertEquals(new BankImagesRequested($conversation->getId()->toRfc4122(), 'fr', ['Requin bleu'], 2), $queued[0]->getMessage());
        self::assertTrue($other?->isAcquired(), 'The other worker keeps its lock.');
        $other->release();
    }

    public function testADeletedConversationAsksWikimediaNothing(): void
    {
        self::getContainer()->get(BankImagesHandler::class)(new BankImagesRequested(Uuid::v7()->toRfc4122(), 'fr', ['Requin bleu']));

        self::assertSame([], $this->wikimedia->requests);
        self::assertSame([], $this->queued());
    }

    public function testATurnNamingMoreThanSixSubjectsQueuesTheOthers(): void
    {
        $conversation = $this->conversation();
        $blocks = implode("\n\n", array_map(static fn (int $i): string => "```image\nsubject: Requin ".$i."\n```", range(1, BankImages::MAX_PER_TURN + 2)));

        self::getContainer()->get(BankImages::class)->prepare([$blocks], 'fr', $conversation->getId());

        $queued = $this->queued();
        self::assertCount(1, $queued);
        $message = $queued[0]->getMessage();
        self::assertInstanceOf(BankImagesRequested::class, $message);
        self::assertSame(['Requin 7', 'Requin 8'], $message->subjects, 'Never looked up in the turn, never lost either.');
    }
}
