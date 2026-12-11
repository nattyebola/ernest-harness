<?php

declare(strict_types=1);

namespace App\Entity;

use App\Chat\TurnFailure;
use App\Chat\TurnStatus;
use App\Repository\TurnRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * A turn sent from the site, from the moment it is queued until a day after it ended (docs/architecture/worker.md):
 * its status, its question until the history holds it, where it starts in the
 * history, a stop asked, the failure to show, the worker's heartbeat.
 *
 * The one place a turn's state lives: written by the site (MessageSender, TurnStopper) and the worker
 * (AgentTurnHandler, OrphanTurnReaper) through TurnRepository's conditional updates, read through TurnProgress. Only
 * the text being written and the calls announced stay in turns.cache (a few writes a second, thrown away at the end).
 * Not to be confused with App\Twig\Components\Turn, the bubble that shows it.
 */
#[ORM\Entity(repositoryClass: TurnRepository::class)]
#[ORM\Table(name: 'turn')]
#[ORM\Index(name: 'turn_status_queued_at', columns: ['status', 'queued_at'])]
#[ORM\Index(name: 'turn_conversation_queued_at', columns: ['conversation_id', 'queued_at'])]
class Turn
{
    #[ORM\Column(length: 16, enumType: TurnStatus::class)]
    private TurnStatus $status = TurnStatus::Queued;

    /** Number of stored messages when the worker started the turn: from there on, the history's messages are its own. */
    #[ORM\Column(nullable: true)]
    private ?int $storedBefore = null;

    /** TurnFailure::STOPPED or MODEL_OFF once a stop was asked: the first one is kept. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $stopRequested = null;

    /** The failure note to show under the thread (a TurnFailure kind), null when the history holds it or none. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $failure = null;

    /** The question shown with the failure when the history does not hold it. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $failureQuestion = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $queuedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** Last sign of life of the worker running it (TurnHeartbeat); a running turn without one for long is an orphan. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $heartbeatAt = null;

    public function __construct(
        /** The turn's id (AgentTurn::$turnId, a UUID v7), also in model_call and turn_metrics. */
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Conversation $conversation,
        /** Shown in the bubble while the history does not hold it yet; deleted with the row, a day after the turn. */
        #[ORM\Column(type: Types::TEXT)]
        private string $question,
    ) {
        $this->queuedAt = now();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation;
    }

    public function getQuestion(): string
    {
        return $this->question;
    }

    public function getStatus(): TurnStatus
    {
        return $this->status;
    }

    public function getStoredBefore(): ?int
    {
        return $this->storedBefore;
    }

    public function getStopRequested(): ?string
    {
        return $this->stopRequested;
    }

    public function getFailure(): ?TurnFailure
    {
        return null === $this->failure ? null : new TurnFailure($this->failure, $this->failureQuestion);
    }

    public function getQueuedAt(): \DateTimeImmutable
    {
        return $this->queuedAt;
    }
}
