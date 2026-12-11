<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * An attempt at a trial that the provider's rate limit stopped (App\Eval\TrialRateLimited): no EvalTrial row (it says
 * nothing about the model), but the calls it made before were paid. Kept so that the series' cost and its cost cap
 * count them (EvalTrialRepository::costOf()), and so that deleting the series removes their turn_metrics too.
 */
#[ORM\Entity]
#[ORM\Index(name: 'eval_abandoned_trial_label', columns: ['label'])]
class EvalAbandonedTrial
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        /** The series' label, like EvalTrial's. */
        #[ORM\Column(length: 120)]
        private string $label,
        #[ORM\Column(length: 255)]
        private string $scenario,
        #[ORM\Column]
        private int $number,
        #[ORM\Column(type: UuidType::NAME)]
        private Uuid $conversationId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $abandonedAt,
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

    public function getScenario(): string
    {
        return $this->scenario;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getConversationId(): Uuid
    {
        return $this->conversationId;
    }

    public function getAbandonedAt(): \DateTimeImmutable
    {
        return $this->abandonedAt;
    }
}
