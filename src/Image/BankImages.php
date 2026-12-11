<?php

declare(strict_types=1);

namespace App\Image;

use App\Entity\BankImage;
use App\Markdown\Block\ImageBlock;
use App\Markdown\TextSegments;
use App\Message\BankImagesRequested;
use App\Repository\BankImageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Photos of the subjects named in ```image blocks (docs/rendering.md), looked up at
 * Wikimedia by the worker at the end of a turn (prepare()), then only read by the pages (BankImageRepository): a page
 * never waits for Wikimedia. The browser loads the photos from Wikimedia (WikipediaImages::THUMBNAIL_HOSTS).
 *
 * The subjects a turn could not settle (Wikimedia refused or did not answer, or past MAX_PER_TURN) are queued
 * (BankImagesRequested) and looked up again a few minutes later (retry()).
 */
final readonly class BankImages
{
    /** Subjects looked up per turn at most: each costs a few requests to Wikimedia before the turn ends. */
    public const int MAX_PER_TURN = 6;

    /**
     * A subject's lookup takes a few requests, each of which may wait for its slot and for Wikimedia's 429s
     * (WikimediaRateLimitedClient: up to MAX_RETRIES × MAX_WAIT): five minutes cover the usual worst; past them, the
     * lock is checked again before storing.
     */
    private const float LOCK_TTL = 300.0;

    public function __construct(
        private TextSegments $segments,
        private BankImageRepository $images,
        private EntityManagerInterface $entityManager,
        private WikipediaImages $wikipedia,
        private ClockInterface $clock,
        private LockFactory $locks,
        private LoggerInterface $logger,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Looks up the photos the texts of a turn ask for and that are not known yet in this language; queues the others.
     * Never throws: a failure leaves the photo "not available yet" on the page, the turn goes on.
     *
     * @param list<string>            $texts   the turn's answers
     * @param (\Closure(): void)|null $between called between two subjects (the turn refreshes its locks: each
     *                                         subject may take several requests to Wikimedia)
     */
    public function prepare(array $texts, string $locale, Uuid $conversationId, ?\Closure $between = null): void
    {
        try {
            $subjects = $this->subjects($texts, $locale);
        } catch (\Throwable $exception) {
            $this->logger->warning('Photos not looked up: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

            return;
        }

        $left = [
            ...$this->lookUp(\array_slice($subjects, 0, self::MAX_PER_TURN, true), $locale, $between),
            ...\array_slice($subjects, self::MAX_PER_TURN, null, true),
        ];
        $this->queue(new BankImagesRequested($conversationId->toRfc4122(), $locale, array_values($left)));
    }

    /**
     * Looks up again the subjects a turn left (BankImagesHandler), queues those still missing unless this was the
     * last attempt. Never throws.
     *
     * @return bool whether some subject was settled (its photos, or none found): the page has to show it
     */
    public function retry(BankImagesRequested $request): bool
    {
        $subjects = [];
        foreach ($request->subjects as $subject) {
            $subjects[BankImage::keyOf($subject, $request->locale)] = $subject;
        }
        $left = $this->lookUp($subjects, $request->locale);

        if ([] !== $left && $request->attempt >= BankImagesRequested::MAX_ATTEMPTS) {
            $this->logger->warning('Photos of {subjects} still not fetched after {attempts} attempts: looked up again when a turn names them.', ['subjects' => implode(', ', $left), 'attempts' => $request->attempt]);
        } else {
            $this->queue(new BankImagesRequested($request->conversationId, $request->locale, array_values($left), $request->attempt + 1));
        }

        return \count($left) < \count($subjects);
    }

    /**
     * Looks up the subjects not known yet in this language.
     *
     * @param array<string, string> $subjects by key in the bank
     *
     * @return array<string, string> those that failed, by key
     */
    private function lookUp(array $subjects, string $locale, ?\Closure $between = null): array
    {
        $left = [];
        foreach ($subjects as $key => $subject) {
            try {
                // Two workers naming the same subject: the second one waits, then finds the first one's row (a unique
                // key violation would close the worker's EntityManager, and the turn with it).
                $lock = $this->locks->createLock('bank-image-'.$key, ttl: self::LOCK_TTL);
                $lock->acquire(true);
                try {
                    if (!$this->images->ofSubject($subject, $locale) instanceof BankImage) {
                        $found = $this->wikipedia->find($subject, $locale);
                        // Wikimedia's waits may outlast the lock: still ours, or lost to a worker that may have stored
                        // the subject meanwhile (LockConflictedException: left for a later lookup, never a duplicate).
                        $lock->refresh();
                        $this->store($subject, $locale, $found);
                    }
                } finally {
                    $lock->release();
                }
                if ($between instanceof \Closure) {
                    $between();
                }
            } catch (\Throwable $exception) {
                // Not recorded: the subject is queued, and looked up again the next time a turn names it.
                $this->logger->warning('Photos of "{subject}" not fetched: {message}', ['subject' => $subject, 'message' => $exception->getMessage(), 'exception' => $exception]);
                $left[$key] = $subject;
            }
        }

        return $left;
    }

    /** Sends the request with its delay, when it names a subject. Never throws: the subjects stay pending. */
    private function queue(BankImagesRequested $request): void
    {
        if ([] === $request->subjects) {
            return;
        }
        try {
            $this->bus->dispatch($request, [new DelayStamp($request->delayMs())]);
        } catch (\Throwable $exception) {
            $this->logger->warning('Photos of {subjects} not queued: {message}', ['subjects' => implode(', ', $request->subjects), 'message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    /**
     * The subjects the texts' ```image blocks name, by their key in the bank. Only the blocks' code is read: never a
     * map drawn nor a figure parsed by the worker for this.
     *
     * @param list<string> $texts
     *
     * @return array<string, string>
     */
    private function subjects(array $texts, string $locale): array
    {
        $subjects = [];
        foreach ($texts as $text) {
            foreach ($this->segments->codesOf($text, ImageBlock::LANGUAGE) as $code) {
                $subject = ImageRequest::parse($code)?->subject;
                if (null !== $subject) {
                    $subjects[BankImage::keyOf($subject, $locale)] = $subject;
                }
            }
        }

        return $subjects;
    }

    private function store(string $subject, string $locale, ?SubjectPhotos $found): void
    {
        $image = $found instanceof SubjectPhotos
            ? BankImage::withPhotos($subject, $locale, $this->clock->now(), $found->title, $found->photos)
            : BankImage::withoutPhotos($subject, $locale, $this->clock->now());

        // Flushed alone: the worker flushed the turn's own changes before (AgentTurnHandler).
        $this->entityManager->persist($image);
        $this->entityManager->flush();
        $this->entityManager->detach($image);
    }
}
