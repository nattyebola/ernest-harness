<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EvalSeries;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EvalSeries>
 */
class EvalSeriesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EvalSeries::class);
    }

    /**
     * One more trial of the series is over. In one UPDATE: two workers may finish trials of the same series at once.
     */
    public function countTrialDone(int $id): void
    {
        $this->createQueryBuilder('s')
            ->update()
            ->set('s.trialsDone', 's.trialsDone + 1')
            ->where('s.id = :id')
            ->setParameter('id', $id)
            ->getQuery()->execute();
    }

    /**
     * Queued → running, unless it was closed meanwhile (the page cancels it while the worker starts a trial). A
     * conditional UPDATE: the worker and the page write the status, never a stale copy of it.
     */
    public function markRunning(int $id): void
    {
        $this->createQueryBuilder('s')
            ->update()
            ->set('s.status', ':running')
            ->where('s.id = :id')
            ->andWhere('s.status = :queued')
            ->setParameter('running', EvalSeries::RUNNING)
            ->setParameter('queued', EvalSeries::QUEUED)
            ->setParameter('id', $id)
            ->getQuery()->execute();
    }

    /**
     * Closes the series (done, cancelled, cost cap, rate limit) unless something closed it first: a cancellation never
     * overwrites a series just done, and a cancelled series is never reopened as done. Same conditional UPDATE as
     * markRunning(); the entity already loaded is not changed (refresh it to read the status).
     *
     * @return bool whether this call closed it
     */
    public function close(int $id, string $status, \DateTimeImmutable $at): bool
    {
        if (\in_array($status, EvalSeries::OPEN, true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" does not close a series.', $status));
        }

        return 0 < $this->createQueryBuilder('s')
            ->update()
            ->set('s.status', ':status')
            ->set('s.finishedAt', ':at')
            ->where('s.id = :id')
            ->andWhere('s.status IN (:open)')
            ->setParameter('status', $status)
            ->setParameter('at', $at, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('id', $id)
            ->setParameter('open', EvalSeries::OPEN)
            ->getQuery()->execute();
    }

    /**
     * @param int|null $limit null: every series (the admin list, filtered and paged in PHP: a few dozen series)
     *
     * @return list<EvalSeries> newest first
     */
    public function latest(?int $limit = 50): array
    {
        // By date, not id: the console series rebuilt from their trials (migration Version20261201205351) got later ids.
        return $this->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    /**
     * The latest finished series of each model (the one its global score comes from).
     *
     * @return array<string, EvalSeries> model name => series
     */
    public function latestDonePerModel(): array
    {
        $latest = [];
        foreach ($this->findBy(['status' => EvalSeries::DONE], ['createdAt' => 'ASC', 'id' => 'ASC']) as $series) {
            $latest[$series->getModel()] = $series;
        }

        return $latest;
    }

    /**
     * Series still queued or running (an interrupted console series stays "running" until cancelled on the page).
     *
     * @return list<EvalSeries>
     */
    public function open(): array
    {
        return $this->findBy(['status' => EvalSeries::OPEN]);
    }
}
