<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<ModelCall>
 */
class ModelCallRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModelCall::class);
    }

    /**
     * Calls, their tokens (sent + received, cached included) and cost (US dollars, list price) since $since.
     *
     * @return array{calls: int, tokens: int, cost: float}
     */
    public function totalSince(\DateTimeImmutable $since): array
    {
        $row = $this->createQueryBuilder('c')
            ->select('COUNT(c.id) AS calls', 'COALESCE(SUM(COALESCE(c.promptTokens, 0) + COALESCE(c.completionTokens, 0)), 0) AS tokens', 'COALESCE(SUM(c.cost), 0) AS cost')
            ->where('c.createdAt >= :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleResult();
        $row = \is_array($row) ? $row : [];

        return [
            'calls' => \is_numeric($row['calls'] ?? null) ? (int) $row['calls'] : 0,
            'tokens' => \is_numeric($row['tokens'] ?? null) ? (int) $row['tokens'] : 0,
            'cost' => \is_numeric($row['cost'] ?? null) ? (float) $row['cost'] : 0.0,
        ];
    }

    /**
     * Tokens (sent + received, cached included) and cost (US dollars, list price) of each account's calls since
     * $since; accounts without calls are absent. Console calls (no account) are not counted.
     *
     * @return array<int, array{tokens: int, cost: float}> account id => usage
     */
    public function usageByAccountSince(\DateTimeImmutable $since): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('c.userId AS account', 'COALESCE(SUM(COALESCE(c.promptTokens, 0) + COALESCE(c.completionTokens, 0)), 0) AS tokens', 'COALESCE(SUM(c.cost), 0) AS cost')
            ->where('c.createdAt >= :since')
            ->andWhere('c.userId IS NOT NULL')
            ->groupBy('c.userId')
            ->setParameter('since', $since)
            ->getQuery()
            ->getArrayResult();

        $usage = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_numeric($row['account'] ?? null)) {
                $usage[(int) $row['account']] = [
                    'tokens' => \is_numeric($row['tokens'] ?? null) ? (int) $row['tokens'] : 0,
                    'cost' => \is_numeric($row['cost'] ?? null) ? (float) $row['cost'] : 0.0,
                ];
            }
        }

        return $usage;
    }

    /**
     * Tokens (sent + received, cached included) of one worker turn's calls.
     */
    public function tokensOfTurn(string $turnId): int
    {
        $tokens = $this->createQueryBuilder('c')
            ->select('COALESCE(SUM(COALESCE(c.promptTokens, 0) + COALESCE(c.completionTokens, 0)), 0)')
            ->where('c.turnId = :turn')
            // Voice calls never count in a turn's budget.
            ->andWhere('c.kind = :chat')
            ->setParameter('turn', $turnId)
            ->setParameter('chat', ModelCallKind::Chat)
            ->getQuery()
            ->getSingleScalarResult();

        return \is_numeric($tokens) ? (int) $tokens : 0;
    }

    /**
     * Calls of one conversation, their tokens and cost (US dollars, list price).
     *
     * @return array{calls: int, prompt: int, completion: int, cached: int, cost: float}
     */
    public function totalOf(Uuid $conversation): array
    {
        $row = $this->createQueryBuilder('c')
            ->select('COUNT(c.id) AS calls', 'COALESCE(SUM(c.promptTokens), 0) AS prompt', 'COALESCE(SUM(c.completionTokens), 0) AS completion', 'COALESCE(SUM(c.cachedTokens), 0) AS cached', 'COALESCE(SUM(c.cost), 0) AS cost')
            ->where('c.conversationId = :conversation')
            ->setParameter('conversation', $conversation, UuidType::NAME)
            ->getQuery()
            ->getSingleResult();
        $row = \is_array($row) ? $row : [];
        $int = static fn (string $key): int => \is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;

        return [
            'calls' => $int('calls'),
            'prompt' => $int('prompt'),
            'completion' => $int('completion'),
            'cached' => $int('cached'),
            'cost' => \is_numeric($row['cost'] ?? null) ? (float) $row['cost'] : 0.0,
        ];
    }

    /**
     * What the voice cost a conversation, by turn: its question spoken into the microphone (transcription) and its
     * answer read aloud (speech); calls, equivalent tokens (VoiceTokens; null when none was known: prompt for a
     * transcription, completion for a speech call), cost (US dollars, list price), and whether its question was spoken.
     *
     * @return array<string, array{calls: int, prompt: ?int, completion: ?int, cost: float, spoken: bool}>
     */
    public function voiceOf(Uuid $conversation): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('c.turnId AS turn', 'c.kind AS kind', 'COUNT(c.id) AS calls', 'SUM(c.promptTokens) AS prompt', 'SUM(c.completionTokens) AS completion', 'COALESCE(SUM(c.cost), 0) AS cost')
            ->where('c.conversationId = :conversation')
            ->andWhere('c.kind IN (:voice)')
            ->andWhere('c.turnId IS NOT NULL')
            ->groupBy('c.turnId', 'c.kind')
            ->setParameter('conversation', $conversation, UuidType::NAME)
            ->setParameter('voice', [ModelCallKind::Speech->value, ModelCallKind::Transcription->value])
            ->getQuery()
            ->getArrayResult();

        $turns = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !\is_string($row['turn'] ?? null)) {
                continue;
            }
            $spoken = ModelCallKind::Transcription === $row['kind'] || ModelCallKind::Transcription->value === $row['kind'];
            $turn = $turns[$row['turn']] ?? ['calls' => 0, 'prompt' => null, 'completion' => null, 'cost' => 0.0, 'spoken' => false];
            $tokens = \is_numeric($row[$spoken ? 'prompt' : 'completion'] ?? null) ? (int) $row[$spoken ? 'prompt' : 'completion'] : null;
            $turns[$row['turn']] = [
                'calls' => $turn['calls'] + (\is_numeric($row['calls'] ?? null) ? (int) $row['calls'] : 0),
                'prompt' => $spoken ? $tokens : $turn['prompt'],
                'completion' => $spoken ? $turn['completion'] : $tokens,
                'cost' => $turn['cost'] + (\is_numeric($row['cost'] ?? null) ? (float) $row['cost'] : 0.0),
                'spoken' => $turn['spoken'] || $spoken,
            ];
        }

        return $turns;
    }

    /**
     * An account's transcriptions not yet sent, among these ids: the ones a sent message may bring to its turn.
     *
     * @param list<int> $ids
     *
     * @return list<ModelCall>
     */
    public function unsentTranscriptions(int $userId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<ModelCall> $calls */
        $calls = $this->createQueryBuilder('c')
            ->where('c.id IN (:ids)')
            ->andWhere('c.userId = :user')
            ->andWhere('c.kind = :transcription')
            ->andWhere('c.turnId IS NULL')
            ->setParameter('ids', $ids)
            ->setParameter('user', $userId)
            ->setParameter('transcription', ModelCallKind::Transcription)
            ->getQuery()
            ->getResult();

        return $calls;
    }
}
