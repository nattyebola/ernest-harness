<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EvalTrialRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One run of an eval scenario (bin/console eval:run): its verdict and each check's. The turns it made are in
 * turn_metrics, found by conversation id; its transcript in var/evals/<label>/. No model text here.
 */
#[ORM\Entity(repositoryClass: EvalTrialRepository::class)]
#[ORM\Index(name: 'eval_trial_label', columns: ['label'])]
class EvalTrial
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<array{phrase: string, verdict: string, detail: string}> $checks
     */
    public function __construct(
        /** The series' name (eval:run --label), shared by all its trials. */
        #[ORM\Column(length: 120)]
        private string $label,
        #[ORM\Column(length: 255)]
        private string $file,
        #[ORM\Column(length: 255)]
        private string $scenario,
        /** 1 to N, also the seed of generated data. */
        #[ORM\Column]
        private int $number,
        /** The connector's key (ModelCatalog name); the column keeps its name from the time of one agent per model. */
        #[ORM\Column(name: 'agent', length: 64)]
        private string $connector,
        #[ORM\Column(length: 255)]
        private string $model,
        #[ORM\Column(type: UuidType::NAME)]
        private Uuid $conversationId,
        /** App\Eval\Verdict value. */
        #[ORM\Column(length: 16)]
        private string $verdict,
        #[ORM\Column(type: Types::JSON)]
        private array $checks,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column]
        private int $durationMs,
        /** The error that stopped the trial (a failed turn, a setup error), if any. */
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $error = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getFile(): string
    {
        return $this->file;
    }

    public function getScenario(): string
    {
        return $this->scenario;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getConnector(): string
    {
        return $this->connector;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getConversationId(): Uuid
    {
        return $this->conversationId;
    }

    public function getVerdict(): string
    {
        return $this->verdict;
    }

    /**
     * @return list<array{phrase: string, verdict: string, detail: string}>
     */
    public function getChecks(): array
    {
        return $this->checks;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}
