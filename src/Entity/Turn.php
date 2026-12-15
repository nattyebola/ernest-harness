<?php

declare(strict_types=1);

namespace App\Entity;

use App\Chat\ChoiceAnswers;
use App\Chat\TurnStatus;
use App\Repository\TurnRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A turn sent from the site, from the moment it is queued until a day after it ended (docs/architecture/worker.md):
 * its status, its question and what goes with it, where it starts in the history, a stop asked, how it failed, the
 * worker's heartbeat.
 *
 * Read only: created by TurnRepository::add() and changed by its conditional updates. Only the text being written and
 * the calls announced live elsewhere (turns.cache, TurnProgress). At most one turn of a conversation is queued or
 * running: the partial unique index decides between two sends at the same moment. Not to be confused with
 * App\Twig\Components\Turn, the bubble that shows it.
 */
#[ORM\Entity(repositoryClass: TurnRepository::class, readOnly: true)]
#[ORM\Table(name: 'turn')]
#[ORM\Index(name: 'turn_status_queued_at', columns: ['status', 'queued_at'])]
#[ORM\Index(name: 'turn_conversation_queued_at', columns: ['conversation_id', 'queued_at'])]
// TurnStatus::active(), written as PostgreSQL gives it back: otherwise every doctrine:migrations:diff recreates it.
#[ORM\UniqueConstraint(name: 'turn_one_active', columns: ['conversation_id'], options: ['where' => "(((status)::text = 'queued'::text) OR ((status)::text = 'running'::text))"])]
class Turn
{
    #[ORM\Column(length: 16, enumType: TurnStatus::class)]
    private TurnStatus $status;

    /** The turn's id (a UUID v7), also in AgentTurn, model_call and turn_metrics. */
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    /** Shown in the bubble while the history does not hold it yet; deleted with the row, a day after the turn. */
    #[ORM\Column(type: Types::TEXT)]
    private string $question;

    /**
     * Answers to the agent's ```choices blocks (ChoiceAnswers::toMetadata()), kept with the question in the history.
     *
     * @var array<mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $answers = null;

    /**
     * The photos and PDFs joined to the question ("scratch/cours.jpg"), described by the worker (App\Attachment).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $attachments = [];

    /** Number of stored messages when the worker started the turn: from there on, the history's messages are its own. */
    #[ORM\Column(nullable: true)]
    private ?int $storedBefore = null;

    /** TurnFailure::STOPPED or MODEL_OFF once a stop was asked: the first one is kept. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $stopRequested = null;

    /** Why it ended without an answer (a TurnFailure kind), null otherwise; shown by TurnProgress::lastFailure(). */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $failure = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $queuedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** Last sign of life of the worker running it (TurnHeartbeat); a running turn without one for long is an orphan. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $heartbeatAt = null;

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

    public function getAnswers(): ?ChoiceAnswers
    {
        return ChoiceAnswers::fromMetadata($this->answers);
    }

    /**
     * @return list<string>
     */
    public function getAttachments(): array
    {
        return $this->attachments;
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

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function getQueuedAt(): \DateTimeImmutable
    {
        return $this->queuedAt;
    }
}
