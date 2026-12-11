<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TurnMetricsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * What one turn did, whatever the model: duration, technical outcome, model calls, tool calls, the
 * harness's retries, tokens. Written by App\Chat\TurnMetricsRecorder for every turn TurnRunner runs (worker,
 * agent:chat, evals), failed ones included.
 *
 * No text at all: deleting a conversation deletes what was said. Account, conversation
 * and turn are plain ids, like ModelCall: the figures survive their deletion. The cost stays in ModelCall (the only
 * source for money), found by turn id.
 */
#[ORM\Entity(repositoryClass: TurnMetricsRepository::class)]
#[ORM\Table(name: 'turn_metrics')]
#[ORM\Index(name: 'turn_metrics_started_at', columns: ['started_at'])]
#[ORM\Index(name: 'turn_metrics_conversation', columns: ['conversation_id'])]
class TurnMetrics
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<string> $retries the guards that retried the turn, in order (EmptyAnswer::NAME…)
     */
    public function __construct(
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column]
        private int $durationMs,
        /** The connector's key (ModelCatalog name); the column keeps its name from the time of one agent per model. */
        #[ORM\Column(name: 'agent', length: 64)]
        private string $connector,
        /** The model it used (the connector's at that time, or another one chosen for an eval). */
        #[ORM\Column(length: 255)]
        private string $model,
        /** TurnOutcome::ANSWERED, EMPTY, TOOL_LIMIT, CONTEXT_FULL, STOPPED, FAILED or a sharing limit. */
        #[ORM\Column(length: 32)]
        private string $outcome,
        #[ORM\Column]
        private int $modelCalls,
        #[ORM\Column]
        private int $toolCalls,
        #[ORM\Column(type: Types::JSON)]
        private array $retries,
        #[ORM\Column(nullable: true)]
        private ?int $promptTokens = null,
        #[ORM\Column(nullable: true)]
        private ?int $completionTokens = null,
        #[ORM\Column(nullable: true)]
        private ?int $cachedTokens = null,
        #[ORM\Column(nullable: true)]
        private ?int $userId = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $conversationId = null,
        /** The worker turn (AgentTurn::$turnId); null from the console. */
        #[ORM\Column(type: Types::GUID, nullable: true)]
        private ?string $turnId = null,
        /** Hash of the system prompt the turn was sent with (App\Entity\SystemPrompt); null: unknown. */
        #[ORM\Column(length: SystemPrompt::HASH_LENGTH, nullable: true)]
        private ?string $systemPrompt = null,
    ) {
    }

    public function getSystemPrompt(): ?string
    {
        return $this->systemPrompt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getConnector(): string
    {
        return $this->connector;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getModelCalls(): int
    {
        return $this->modelCalls;
    }

    public function getToolCalls(): int
    {
        return $this->toolCalls;
    }

    /**
     * @return list<string>
     */
    public function getRetries(): array
    {
        return $this->retries;
    }

    public function getPromptTokens(): ?int
    {
        return $this->promptTokens;
    }

    public function getCompletionTokens(): ?int
    {
        return $this->completionTokens;
    }

    public function getCachedTokens(): ?int
    {
        return $this->cachedTokens;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getConversationId(): ?Uuid
    {
        return $this->conversationId;
    }

    public function getTurnId(): ?string
    {
        return $this->turnId;
    }
}
