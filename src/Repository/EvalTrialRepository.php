<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EvalAbandonedTrial;
use App\Entity\EvalTrial;
use App\Entity\ModelCall;
use App\Entity\TurnMetrics;
use App\Eval\Verdict;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EvalTrial>
 */
class EvalTrialRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EvalTrial::class);
    }

    /**
     * A series, per scenario: trials, verdicts, and the averages of their turns (turn_metrics, joined by conversation).
     * ok: the trials that passed, EXTRA included; extra: those of them with the tag.
     *
     * Cost: OpenRouter's exact cost of the trials' model calls (model_call), per trial; null for a local model.
     *
     * @return list<array{scenario: string, connector: string, model: string, trials: int, ok: int, extra: int, seconds: float, modelCalls: float, toolCalls: float, completionTokens: float, cost: float|null}>
     */
    public function summary(string $label): array
    {
        $trials = $this->createQueryBuilder('t')
            ->select('t.scenario', 't.connector', 't.model', 'COUNT(t.id) AS trials')
            ->addSelect('SUM(CASE WHEN t.verdict IN (:passed) THEN 1 ELSE 0 END) AS ok')
            ->addSelect('SUM(CASE WHEN t.verdict = :extra THEN 1 ELSE 0 END) AS extra')
            ->where('t.label = :label')
            ->addSelect('MIN(t.id) AS HIDDEN first')
            ->groupBy('t.scenario', 't.connector', 't.model')
            ->orderBy('first')
            ->setParameter('label', $label)
            ->setParameter('passed', Verdict::passedValues())
            ->setParameter('extra', Verdict::Extra->value)
            ->getQuery()->getArrayResult();

        // Turns per scenario: a trial may ask several questions, so the averages are per trial (sums of its turns).
        $turns = $this->getEntityManager()->createQueryBuilder()
            ->select('t.scenario', 'SUM(m.durationMs) AS duration', 'SUM(m.modelCalls) AS modelCalls', 'SUM(m.toolCalls) AS toolCalls', 'SUM(COALESCE(m.completionTokens, 0)) AS completionTokens')
            ->from(EvalTrial::class, 't')
            ->join(TurnMetrics::class, 'm', 'WITH', 'm.conversationId = t.conversationId')
            ->where('t.label = :label')
            ->groupBy('t.scenario')
            ->setParameter('label', $label)
            ->getQuery()->getArrayResult();
        $sums = [];
        foreach ($turns as $row) {
            $sums[$this->string($row, 'scenario')] = $row;
        }
        $costs = [];
        $billed = $this->getEntityManager()->createQueryBuilder()
            ->select('t.scenario', 'SUM(c.cost) AS cost')
            ->from(EvalTrial::class, 't')
            ->join(ModelCall::class, 'c', 'WITH', 'c.conversationId = t.conversationId')
            ->where('t.label = :label')
            ->groupBy('t.scenario')
            ->setParameter('label', $label)
            ->getQuery()->getArrayResult();
        foreach ($billed as $row) {
            $costs[$this->string($row, 'scenario')] = $this->number($row, 'cost');
        }

        $summary = [];
        foreach ($trials as $row) {
            $scenario = $this->string($row, 'scenario');
            $turn = $sums[$scenario] ?? [];
            $count = max(1, $this->number($row, 'trials'));
            $summary[] = [
                'scenario' => $scenario,
                'connector' => $this->string($row, 'connector'),
                'model' => $this->string($row, 'model'),
                'trials' => (int) $this->number($row, 'trials'),
                'ok' => (int) $this->number($row, 'ok'),
                'extra' => (int) $this->number($row, 'extra'),
                'seconds' => $this->number($turn, 'duration') / 1000 / $count,
                'modelCalls' => $this->number($turn, 'modelCalls') / $count,
                'toolCalls' => $this->number($turn, 'toolCalls') / $count,
                'completionTokens' => $this->number($turn, 'completionTokens') / $count,
                'cost' => isset($costs[$scenario]) ? $costs[$scenario] / $count : null,
            ];
        }

        return $summary;
    }

    /**
     * What a series cost so far: OpenRouter's exact cost of its trials' model calls (US dollars), the attempts the
     * rate limit stopped included (paid all the same).
     */
    public function costOf(string $label): float
    {
        return $this->costsOf([$label])[$label] ?? 0.0;
    }

    /**
     * Cost so far of each series, like costOf(), in two queries (the list is refreshed every few seconds while a series
     * runs).
     *
     * @param list<string> $labels
     *
     * @return array<string, float> label => dollars; a series without any model call is absent
     */
    public function costsOf(array $labels): array
    {
        if ([] === $labels) {
            return [];
        }
        $costs = [];
        foreach ([EvalTrial::class, EvalAbandonedTrial::class] as $trials) {
            $rows = $this->getEntityManager()->createQueryBuilder()
                ->select('t.label', 'SUM(c.cost) AS cost')
                ->from($trials, 't')
                ->join(ModelCall::class, 'c', 'WITH', 'c.conversationId = t.conversationId')
                ->where('t.label IN (:labels)')
                ->groupBy('t.label')
                ->setParameter('labels', $labels)
                ->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $label = $this->string($row, 'label');
                $costs[$label] = ($costs[$label] ?? 0.0) + $this->number($row, 'cost');
            }
        }

        return $costs;
    }

    /**
     * Trials and passed trials (OK or EXTRA) of each series, all scenarios together.
     *
     * @param list<string> $labels
     *
     * @return array<string, array{trials: int, ok: int}> label => counts
     */
    public function countsOf(array $labels): array
    {
        if ([] === $labels) {
            return [];
        }
        $rows = $this->createQueryBuilder('t')
            ->select('t.label', 'COUNT(t.id) AS trials', 'SUM(CASE WHEN t.verdict IN (:passed) THEN 1 ELSE 0 END) AS ok')
            ->where('t.label IN (:labels)')
            ->groupBy('t.label')
            ->setParameter('labels', $labels)
            ->setParameter('passed', Verdict::passedValues())
            ->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$this->string($row, 'label')] = ['trials' => (int) $this->number($row, 'trials'), 'ok' => (int) $this->number($row, 'ok')];
        }

        return $counts;
    }

    /**
     * What the global score of each series is made of: per scenario, its trials and those that passed (OK or EXTRA:
     * the expected value is in the answer); and the series' cost.
     *
     * @param list<string> $labels
     *
     * @return array<string, array{scenarios: list<array{trials: int, passed: int}>, cost: float}> by label
     */
    public function scoreDataOf(array $labels): array
    {
        if ([] === $labels) {
            return [];
        }
        $rows = $this->createQueryBuilder('t')
            ->select('t.label', 'COUNT(t.id) AS trials', 'SUM(CASE WHEN t.verdict IN (:passed) THEN 1 ELSE 0 END) AS passed')
            ->where('t.label IN (:labels)')
            ->groupBy('t.label', 't.file', 't.scenario')
            ->setParameter('labels', $labels)
            ->setParameter('passed', Verdict::passedValues())
            ->getQuery()->getArrayResult();
        $data = [];
        foreach ($rows as $row) {
            $data[$this->string($row, 'label')]['scenarios'][] = ['trials' => (int) $this->number($row, 'trials'), 'passed' => (int) $this->number($row, 'passed')];
        }
        $costs = $this->getEntityManager()->createQueryBuilder()
            ->select('t.label', 'COALESCE(SUM(c.cost), 0) AS cost')
            ->from(EvalTrial::class, 't')
            ->join(ModelCall::class, 'c', 'WITH', 'c.conversationId = t.conversationId')
            ->where('t.label IN (:labels)')
            ->groupBy('t.label')
            ->setParameter('labels', $labels)
            ->getQuery()->getArrayResult();
        $cost = [];
        foreach ($costs as $row) {
            $cost[$this->string($row, 'label')] = $this->number($row, 'cost');
        }

        return array_map(static fn (string $label): array => ['scenarios' => $data[$label]['scenarios'], 'cost' => $cost[$label] ?? 0.0], array_combine(array_keys($data), array_keys($data)));
    }

    /**
     * Average cost of one trial of a file on a model, from the past series; null when it never ran there or cost
     * nothing (a local model).
     */
    public function averageCost(string $file, string $model): ?float
    {
        $trials = $this->count(['file' => $file, 'model' => $model]);
        if (0 === $trials) {
            return null;
        }
        $cost = $this->getEntityManager()->createQueryBuilder()
            ->select('SUM(c.cost)')
            ->from(EvalTrial::class, 't')
            ->join(ModelCall::class, 'c', 'WITH', 'c.conversationId = t.conversationId')
            ->where('t.file = :file AND t.model = :model')
            ->setParameter('file', $file)
            ->setParameter('model', $model)
            ->getQuery()->getSingleScalarResult();

        return is_numeric($cost) && (float) $cost > 0 ? (float) $cost / $trials : null;
    }

    /**
     * Average tokens of one trial of a file, whatever the model (turn_metrics); null when it never ran.
     *
     * @return array{prompt: float, completion: float}|null
     */
    public function averageTokens(string $file): ?array
    {
        $trials = $this->count(['file' => $file]);
        if (0 === $trials) {
            return null;
        }
        $row = $this->getEntityManager()->createQueryBuilder()
            ->select('SUM(COALESCE(m.promptTokens, 0)) AS prompt', 'SUM(COALESCE(m.completionTokens, 0)) AS completion')
            ->from(EvalTrial::class, 't')
            ->join(TurnMetrics::class, 'm', 'WITH', 'm.conversationId = t.conversationId')
            ->where('t.file = :file')
            ->setParameter('file', $file)
            ->getQuery()->getSingleResult();

        return ['prompt' => $this->number($row, 'prompt') / $trials, 'completion' => $this->number($row, 'completion') / $trials];
    }

    private function string(mixed $row, string $key): string
    {
        $value = \is_array($row) ? $row[$key] ?? null : null;

        return \is_scalar($value) ? (string) $value : '';
    }

    private function number(mixed $row, string $key): float
    {
        $value = \is_array($row) ? $row[$key] ?? null : null;

        return \is_numeric($value) ? (float) $value : 0.0;
    }
}
