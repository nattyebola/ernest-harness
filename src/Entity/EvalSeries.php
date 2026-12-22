<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EvalSeriesRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An eval series queued from the admin (EvalQueue): which files, on which agent and model, how many runs, its cost cap,
 * and how far it got. Each of its trials is an EvalTrialRequested message, then an EvalTrial row with the same label.
 * The account that asked is a plain id, like ModelCall.
 */
#[ORM\Entity(repositoryClass: EvalSeriesRepository::class)]
#[ORM\Index(name: 'eval_series_model', columns: ['model'])]
class EvalSeries
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string DONE = 'done';
    public const string CANCELLED = 'cancelled';
    // Its cost reached the cap set when it was queued: the remaining trials were skipped.
    public const string COST_CAP = 'cost_cap';
    // The provider's rate limit stopped a trial again and again (App\Eval\TrialRateLimited): the rest was skipped.
    public const string RATE_LIMITED = 'rate_limited';
    /** More trials may still run: every other status is final. */
    public const array OPEN = [self::QUEUED, self::RUNNING];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $status = self::QUEUED;

    #[ORM\Column]
    private int $trialsDone = 0;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /**
     * @param list<string> $files     eval files, relative to the project ("evals/bulletins.feature")
     * @param list<string> $providers OpenRouter providers the model is pinned to (none: OpenRouter's routing)
     */
    public function __construct(
        #[ORM\Column(length: 120, unique: true)]
        private string $label,
        #[ORM\Column(type: Types::JSON)]
        private array $files,
        /** The connector's key (ModelCatalog name); the column keeps its name from the time of one agent per model. */
        #[ORM\Column(name: 'agent', length: 64)]
        private string $connector,
        #[ORM\Column(length: 255)]
        private string $model,
        #[ORM\Column(type: Types::JSON)]
        private array $providers,
        #[ORM\Column]
        private int $runs,
        #[ORM\Column]
        private int $trialsTotal,
        /** US dollars (OpenRouter's exact cost); null: only the harness's monthly net. */
        #[ORM\Column(nullable: true)]
        private ?float $maxCost,
        #[ORM\Column(nullable: true)]
        private ?int $requestedBy,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        /**
         * The system prompt of each language, frozen when the series was created: locale => hash (App\Entity\SystemPrompt).
         * Its trials use these texts whatever the admin changes meanwhile (ModelChoice::freezeSystemPrompts()).
         *
         * @var array<string, string>
         */
        #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
        private array $systemPrompts = [],
        /**
         * The admins' additional instructions, frozen the same way; empty: run without them (or there were none).
         *
         * @var array<string, string>
         */
        #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
        private array $additions = [],
    ) {
    }

    /**
     * @return array<string, string> locale => hash of the additional instructions its trials use
     */
    public function getAdditions(): array
    {
        return $this->additions;
    }

    /**
     * @return array<string, string> locale => hash of the system prompt its trials use
     */
    public function getSystemPrompts(): array
    {
        return $this->systemPrompts;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @return list<string>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    public function getConnector(): string
    {
        return $this->connector;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * @return list<string>
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    public function getRuns(): int
    {
        return $this->runs;
    }

    public function getTrialsTotal(): int
    {
        return $this->trialsTotal;
    }

    public function getTrialsDone(): int
    {
        return $this->trialsDone;
    }

    public function getMaxCost(): ?float
    {
        return $this->maxCost;
    }

    public function getRequestedBy(): ?int
    {
        return $this->requestedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * True when no more trial will run: done, cancelled, stopped by its cost cap or by the provider's rate limit.
     */
    public function isClosed(): bool
    {
        return !\in_array($this->status, self::OPEN, true);
    }

    /**
     * A console series, running from its creation: before it is saved only. A saved series changes status through
     * EvalSeriesRepository (markRunning(), close()), whose conditional updates two processes cannot undo.
     */
    public function start(): void
    {
        if (null !== $this->id) {
            throw new \LogicException('A saved series starts through EvalSeriesRepository::markRunning().');
        }
        $this->status = self::RUNNING;
    }
}
