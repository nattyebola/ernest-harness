<?php

declare(strict_types=1);

namespace App\Eval;

use App\Entity\EvalAbandonedTrial;
use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Entity\TurnMetrics;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Deletes eval series from the admin: each series' row, its trials (and its attempts the rate limit stopped), the
 * turn_metrics rows of their conversations (nothing of a deleted series stays in the measures) and its transcripts.
 * model_call rows stay: the money was spent. A series still queued or running is skipped: cancel it first.
 */
final readonly class EvalDeletion
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Transcripts $transcripts,
        private LockFactory $locks,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @param iterable<EvalSeries> $series
     *
     * @return int the number of series deleted
     */
    public function delete(iterable $series): int
    {
        $closed = array_values(array_filter([...$series], static fn (EvalSeries $one): bool => $one->isClosed()));
        // The last trial of a cancelled series may still run: it writes its results under the same lock, and finds the
        // series gone (then removes what it left, EvalRunner::keep()) or done before the deletion starts.
        $locks = array_map(fn (EvalSeries $one): SharedLockInterface => EvalRunner::lockOf($this->locks, $one->getLabel()), $closed);
        array_walk($locks, static fn (SharedLockInterface $lock): bool => $lock->acquire(true));
        try {
            // All or nothing: the DQL deletes run at once, the series' rows at the flush.
            $this->entityManager->wrapInTransaction(function () use ($closed): void {
                foreach ($closed as $one) {
                    foreach ([EvalTrial::class, EvalAbandonedTrial::class] as $trials) {
                        // A subquery rather than a list of ids: conversation ids are stored as the platform likes (native uuid in PostgreSQL).
                        $this->entityManager->createQuery(\sprintf(
                            'DELETE FROM %s m WHERE m.conversationId IN (SELECT t.conversationId FROM %s t WHERE t.label = :label)',
                            TurnMetrics::class,
                            $trials,
                        ))->setParameter('label', $one->getLabel())->execute();
                        $this->entityManager->createQuery(\sprintf('DELETE FROM %s t WHERE t.label = :label', $trials))
                            ->setParameter('label', $one->getLabel())->execute();
                    }
                    $this->entityManager->remove($one);
                }
                $this->entityManager->flush();
            });
            // Once the rows are gone: a failed deletion keeps the transcripts of the series still listed.
            foreach ($closed as $one) {
                $this->filesystem->remove($this->transcripts->directoryOf($one->getLabel()));
            }
        } finally {
            array_walk($locks, static fn (SharedLockInterface $lock) => $lock->release());
        }

        return \count($closed);
    }
}
