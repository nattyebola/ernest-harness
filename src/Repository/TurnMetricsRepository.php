<?php

declare(strict_types=1);

namespace App\Repository;

use App\Chat\TurnOutcome;
use App\Entity\TurnMetrics;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TurnMetrics>
 */
class TurnMetricsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TurnMetrics::class);
    }

    /**
     * Totals of the answered turns started since a date, per model: turns, tokens, model calls, duration. Turns
     * without token counts (a provider that gave none) are left out.
     *
     * @return array<string, array{turns: int, input: int, cached: int, output: int, calls: int, ms: int}> by model
     */
    public function answeredTotalsPerModel(\DateTimeImmutable $since): array
    {
        /** @var list<array{model: string, turns: int|string, input: int|string|null, cached: int|string|null, output: int|string|null, calls: int|string|null, ms: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('t')
            ->select('t.model AS model', 'COUNT(t.id) AS turns', 'SUM(t.promptTokens) AS input', 'SUM(COALESCE(t.cachedTokens, 0)) AS cached',
                'SUM(t.completionTokens) AS output', 'SUM(t.modelCalls) AS calls', 'SUM(t.durationMs) AS ms')
            ->where('t.outcome = :answered')
            ->andWhere('t.startedAt >= :since')
            ->andWhere('t.promptTokens IS NOT NULL')
            ->andWhere('t.completionTokens IS NOT NULL')
            ->groupBy('t.model')
            ->setParameter('answered', TurnOutcome::ANSWERED)
            ->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->getArrayResult();

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['model']] = [
                'turns' => (int) $row['turns'],
                'input' => (int) $row['input'],
                'cached' => (int) $row['cached'],
                'output' => (int) $row['output'],
                'calls' => (int) $row['calls'],
                'ms' => (int) $row['ms'],
            ];
        }

        return $totals;
    }
}
