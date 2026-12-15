<?php

declare(strict_types=1);

namespace App\Repository;

use App\Chat\ChoiceAnswers;
use App\Chat\TurnFailure;
use App\Chat\TurnStatus;
use App\Entity\Conversation;
use App\Entity\Turn;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The turns' state. Every change is one conditional UPDATE, so that the site and the
 * workers never overwrite each other: a stop and a pickup of the same queued turn, a late worker and the orphan reaper.
 * Every read refreshes what it returns: the worker is long-running, and a row changes under it.
 *
 * @extends ServiceEntityRepository<Turn>
 */
class TurnRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, Turn::class);
    }

    /**
     * A new message: its turn waits for a worker. False when the conversation already has a turn queued or running:
     * the partial unique index decides between two sends at the same moment (the later one waits for the other's
     * transaction, then gives way). SQL rather than persist(): a refused flush would close the entity manager, and the
     * transaction with it. The conversation's row must be there already.
     *
     * @param list<string> $attachments the photos and PDFs joined to the question
     */
    public function add(Conversation $conversation, string $turnId, string $question, ?ChoiceAnswers $answers = null, array $attachments = []): bool
    {
        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO turn (id, conversation_id, status, question, answers, attachments, queued_at)
                VALUES (:id, :conversation, :status, :question, :answers, :attachments, :now) ON CONFLICT DO NOTHING',
            [
                'id' => $turnId,
                'conversation' => $conversation->getId(),
                'status' => TurnStatus::Queued->value,
                'question' => $question,
                'answers' => $answers?->toMetadata(),
                'attachments' => $attachments,
                'now' => $this->clock->now(),
            ],
            ['conversation' => UuidType::NAME, 'answers' => Types::JSON, 'attachments' => Types::JSON, 'now' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function get(string $turnId): ?Turn
    {
        if (!Uuid::isValid($turnId)) {
            return null;
        }

        return $this->one($this->createQueryBuilder('t')->where('t.id = :id')->setParameter('id', $turnId));
    }

    /**
     * The conversation's turn queued or running, if any: one at most (index turn_one_active).
     */
    public function active(Uuid $conversationId): ?Turn
    {
        return $this->one($this->activeOf($conversationId));
    }

    /**
     * The same, its row locked until the end of the transaction: no worker takes it meanwhile (ConversationDeleter).
     */
    public function lockActive(Uuid $conversationId): ?Turn
    {
        return $this->one($this->activeOf($conversationId), LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * The conversation's latest turn, whatever its status: its failure is the note shown until the next message.
     */
    public function latest(Uuid $conversationId): ?Turn
    {
        return $this->one($this->ofConversation($conversationId)->orderBy('t.queuedAt', 'DESC')->addOrderBy('t.id', 'DESC'));
    }

    /**
     * A worker takes the turn. False when it is no longer queued (stopped meanwhile, taken by another worker, or a
     * message Messenger hands out again after its worker died): the message is skipped.
     */
    public function claim(string $turnId): bool
    {
        $now = $this->clock->now();

        return 1 === $this->change($turnId, [TurnStatus::Queued])
            ->set('t.status', ':running')
            ->set('t.startedAt', ':now')
            ->set('t.heartbeatAt', ':now')
            ->setParameter('running', TurnStatus::Running->value)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()->execute();
    }

    public function begin(string $turnId, int $storedBefore): void
    {
        $this->change($turnId, [TurnStatus::Running])
            ->set('t.storedBefore', ':storedBefore')
            ->setParameter('storedBefore', $storedBefore)
            ->getQuery()->execute();
    }

    /**
     * The running turn's worker is alive. False when the turn is no longer running (the reaper took it for an orphan).
     */
    public function beat(string $turnId): bool
    {
        return 1 === $this->change($turnId, [TurnStatus::Running])
            ->set('t.heartbeatAt', ':now')
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()->execute();
    }

    /**
     * Why the turn must stop: TurnFailure::STOPPED or MODEL_OFF once a stop was asked, null before. FAILED once the turn
     * ended without its worker, or is gone: OrphanTurnReaper took a worker frozen for too long for a dead one and wrote
     * its verdict, so the worker stops rather than call the model again for a turn already over.
     */
    public function stopKind(string $turnId): ?string
    {
        $turn = $this->get($turnId);

        return $turn?->getStatus()->isActive() ? $turn->getStopRequested() : TurnFailure::FAILED;
    }

    /**
     * The first stop asked is kept (TurnFailure::STOPPED or MODEL_OFF).
     */
    public function requestStop(string $turnId, string $kind): void
    {
        $this->change($turnId, TurnStatus::active())
            ->andWhere('t.stopRequested IS NULL')
            ->set('t.stopRequested', ':kind')
            ->setParameter('kind', $kind)
            ->getQuery()->execute();
    }

    /**
     * Ends the turn if it is still in one of these statuses. False when it already ended (or was never there): a
     * worker finishing late after the reaper took its turn for an orphan, a stop racing a pickup.
     *
     * @param ?string                 $failure     a TurnFailure kind, null when it answered
     * @param list<TurnStatus>        $from
     * @param \DateTimeImmutable|null $silentSince only if its worker gave no sign of life since then: one that beats
     *                                             again meanwhile keeps its turn
     */
    public function finish(string $turnId, TurnStatus $status, ?string $failure = null, array $from = [TurnStatus::Running], ?\DateTimeImmutable $silentSince = null): bool
    {
        $change = $this->change($turnId, $from)
            ->set('t.status', ':status')
            ->set('t.finishedAt', ':now')
            ->set('t.failure', ':failure')
            ->setParameter('status', $status->value)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('failure', $failure);
        if ($silentSince instanceof \DateTimeImmutable) {
            $change->andWhere('t.heartbeatAt < :limit')->setParameter('limit', $silentSince, Types::DATETIMETZ_IMMUTABLE);
        }

        return 1 === $change->getQuery()->execute();
    }

    /**
     * Running turns whose worker gave no sign of life since then, of one conversation when one is given.
     *
     * @return list<Turn>
     */
    public function silentSince(\DateTimeImmutable $limit, ?Uuid $conversationId = null): array
    {
        $query = $conversationId instanceof Uuid ? $this->ofConversation($conversationId) : $this->createQueryBuilder('t');

        return $this->many($query
            ->andWhere('t.status = :running')
            ->andWhere('t.heartbeatAt < :limit')
            ->setParameter('running', TurnStatus::Running->value)
            ->setParameter('limit', $limit, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('t.queuedAt'));
    }

    /**
     * Turns still queued that were sent before this date.
     *
     * @return list<Turn>
     */
    public function queuedBefore(\DateTimeImmutable $limit): array
    {
        return $this->many($this->createQueryBuilder('t')
            ->where('t.status = :queued')
            ->andWhere('t.queuedAt < :limit')
            ->setParameter('queued', TurnStatus::Queued->value)
            ->setParameter('limit', $limit, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('t.queuedAt'));
    }

    /**
     * Queued turns, in the order the workers take them (the order they were sent), and the running ones.
     *
     * @return array{list<Turn>, list<Turn>}
     */
    public function queue(): array
    {
        $rows = $this->many($this->createQueryBuilder('t')
            ->where('t.status IN (:active)')
            ->setParameter('active', array_map(static fn (TurnStatus $status): string => $status->value, TurnStatus::active()))
            ->orderBy('t.queuedAt')
            ->addOrderBy('t.id'));

        return [
            array_values(array_filter($rows, static fn (Turn $turn): bool => TurnStatus::Queued === $turn->getStatus())),
            array_values(array_filter($rows, static fn (Turn $turn): bool => TurnStatus::Running === $turn->getStatus())),
        ];
    }

    /**
     * Deletes the turns that ended before this date (their question with them).
     *
     * @return int turns deleted
     */
    public function deleteEndedBefore(\DateTimeImmutable $limit): int
    {
        $deleted = $this->createQueryBuilder('t')
            ->delete()
            ->where('t.status NOT IN (:active)')
            ->andWhere('t.finishedAt < :limit')
            ->setParameter('active', array_map(static fn (TurnStatus $status): string => $status->value, TurnStatus::active()))
            ->setParameter('limit', $limit, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()->execute();

        return \is_int($deleted) ? $deleted : 0;
    }

    /**
     * Whether a turn of one of the account's conversations is queued or running: its commands may be reading the
     * account's files, which every conversation sees.
     */
    public function hasActiveOf(User $owner): bool
    {
        return $this->countActive($this->activeWithConversation()->andWhere('c.owner = :owner')->setParameter('owner', $owner)) > 0;
    }

    public function hasActiveIn(Conversation $conversation): bool
    {
        return $this->countActive($this->activeWithConversation()->andWhere('c.id = :id')->setParameter('id', $conversation->getId(), UuidType::NAME)) > 0;
    }

    public function hasActiveOn(string $connector): bool
    {
        return $this->countActive($this->activeWithConversation()->andWhere('c.connector = :connector')->setParameter('connector', $connector)) > 0;
    }

    /**
     * Whether a turn is queued or running on a connector other than these.
     *
     * @param list<string> $connectors
     */
    public function hasActiveOutside(array $connectors): bool
    {
        $query = $this->activeWithConversation();
        if ([] !== $connectors) {
            $query->andWhere('c.connector NOT IN (:connectors)')->setParameter('connectors', $connectors);
        }

        return $this->countActive($query) > 0;
    }

    /**
     * Conversations on this connector with a turn queued or running.
     *
     * @return list<Conversation>
     */
    public function conversationsActiveOn(string $connector): array
    {
        return array_map(
            static fn (Turn $turn): Conversation => $turn->getConversation(),
            $this->many($this->activeWithConversation()->addSelect('c')->andWhere('c.connector = :connector')->setParameter('connector', $connector)),
        );
    }

    private function activeOf(Uuid $conversationId): QueryBuilder
    {
        return $this->ofConversation($conversationId)
            ->andWhere('t.status IN (:active)')
            ->setParameter('active', array_map(static fn (TurnStatus $status): string => $status->value, TurnStatus::active()));
    }

    private function ofConversation(Uuid $conversationId): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->where('IDENTITY(t.conversation) = :conversation')
            ->setParameter('conversation', $conversationId, UuidType::NAME);
    }

    private function activeWithConversation(): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->join('t.conversation', 'c')
            ->where('t.status IN (:active)')
            ->setParameter('active', array_map(static fn (TurnStatus $status): string => $status->value, TurnStatus::active()));
    }

    private function countActive(QueryBuilder $query): int
    {
        return (int) $query->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * An UPDATE of one turn, applied only while it is in one of these statuses.
     *
     * @param list<TurnStatus> $from
     */
    private function change(string $turnId, array $from): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->update()
            ->where('t.id = :id')
            ->andWhere('t.status IN (:from)')
            ->setParameter('id', $turnId)
            ->setParameter('from', array_map(static fn (TurnStatus $status): string => $status->value, $from));
    }

    private function one(QueryBuilder $query, ?LockMode $lock = null): ?Turn
    {
        $query = $query->setMaxResults(1)->getQuery()->setHint(Query::HINT_REFRESH, true);
        if ($lock instanceof LockMode) {
            $query->setLockMode($lock);
        }
        $turn = $query->getOneOrNullResult();

        return $turn instanceof Turn ? $turn : null;
    }

    /**
     * @return list<Turn>
     */
    private function many(QueryBuilder $query): array
    {
        $result = $query->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return array_values(array_filter(\is_array($result) ? $result : [], static fn (mixed $turn): bool => $turn instanceof Turn));
    }
}
