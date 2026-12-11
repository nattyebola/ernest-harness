<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ModelCallRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One paid model call, with its exact cost as OpenRouter bills it (list price, before the top-up fee and VAT).
 * Agent rounds and compaction summaries alike; written by App\OpenRouter\ModelCallRecorder.
 *
 * Account and conversation are plain ids, not relations: the money stays spent when they are deleted, and the
 * totals must not change. No account: a console call (agent:chat, agent:ping, eval:run); no conversation either for
 * agent:ping.
 *
 * A speech call's cost is first an estimate ($estimated): OpenRouter gives its exact cost only minutes later, and
 * GenerationCostHandler then corrects the row. A streamed chat call's row is written at its
 * first chunk, estimated at 0, then settled by its last chunk, or by GenerationCostHandler when the stream was cut
 * ("Stop", an error).
 *
 * A voice call reports no tokens (VoiceTokens): a speech call reading a conversation's
 * answer holds in $completionTokens its cost converted into tokens at the output price of the conversation's model, a
 * transcription in $promptTokens its cost at the input price, so that both count in the account's share and under the
 * bubble (the one read, the one the spoken question sent) like any call. A transcription gets its turn only once its
 * text is sent (attachTo()); never sent, it stays in the share only.
 */
#[ORM\Entity(repositoryClass: ModelCallRepository::class)]
#[ORM\Index(name: 'model_call_created_at', columns: ['created_at'])]
#[ORM\Index(name: 'model_call_turn', columns: ['turn_id'])]
// A conversation's costs, read at each render of its page (its "$", the voice under its bubbles).
#[ORM\Index(name: 'model_call_conversation', columns: ['conversation_id'])]
class ModelCall
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(length: 255)]
        private string $model,
        /** US dollars, OpenRouter's usage.cost. */
        #[ORM\Column(type: Types::FLOAT)]
        private float $cost,
        #[ORM\Column(nullable: true)]
        private ?int $userId = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $conversationId = null,
        /** The provider that actually served the call (OpenRouter's name, e.g. "Alibaba"). */
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $provider = null,
        #[ORM\Column(nullable: true)]
        private ?int $promptTokens = null,
        #[ORM\Column(nullable: true)]
        private ?int $completionTokens = null,
        #[ORM\Column(nullable: true)]
        private ?int $cachedTokens = null,
        /** OpenRouter's generation id ("gen-…"), to look the call up on openrouter.ai. */
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $generation = null,
        /** The worker turn that made the call (AgentTurn::$turnId), for its token budget; null from the console. */
        #[ORM\Column(type: Types::GUID, nullable: true)]
        private ?string $turnId = null,
        /** The cost is an estimate, still to be corrected with OpenRouter's (speech, a stream not finished yet). */
        #[ORM\Column(options: ['default' => false])]
        private bool $estimated = false,
        #[ORM\Column(length: 16, enumType: ModelCallKind::class, options: ['default' => 'chat'])]
        private ModelCallKind $kind = ModelCallKind::Chat,
        /** A chat call's characters as sent, messages and tool definitions (SentSize); null for a voice call. */
        #[ORM\Column(nullable: true)]
        private ?int $sentChars = null,
        /** The fixed estimate of the photos and PDFs the call carried (SentSize), already inside promptTokens. */
        #[ORM\Column(nullable: true)]
        private ?int $attachmentTokens = null,
    ) {
    }

    public function getSentChars(): ?int
    {
        return $this->sentChars;
    }

    public function getAttachmentTokens(): ?int
    {
        return $this->attachmentTokens;
    }

    public function getKind(): ModelCallKind
    {
        return $this->kind;
    }

    /**
     * A transcription whose text was sent: it belongs to that conversation's turn from now on.
     */
    public function attachTo(Uuid $conversationId, string $turnId): void
    {
        $this->conversationId = $conversationId;
        $this->turnId = $turnId;
    }

    public function isEstimated(): bool
    {
        return $this->estimated;
    }

    /**
     * OpenRouter's exact cost replaces the estimate (and, for a speech call, the tokens it stands for).
     */
    public function correctCost(float $cost, ?string $provider, ?int $equivalentTokens = null): void
    {
        $this->cost = $cost;
        // A speech call's tokens follow its cost (VoiceTokens); null: unchanged.
        $this->completionTokens = $equivalentTokens ?? $this->completionTokens;
        $this->provider = $provider ?? $this->provider;
        $this->estimated = false;
    }

    /**
     * A chat call's exact figures, from its last chunk or from OpenRouter's generation; null: unchanged.
     */
    public function settle(float $cost, ?string $provider, ?int $promptTokens, ?int $completionTokens, ?int $cachedTokens): void
    {
        $this->cost = $cost;
        $this->provider = $provider ?? $this->provider;
        $this->promptTokens = $promptTokens ?? $this->promptTokens;
        $this->completionTokens = $completionTokens ?? $this->completionTokens;
        $this->cachedTokens = $cachedTokens ?? $this->cachedTokens;
        $this->estimated = false;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getCost(): float
    {
        return $this->cost;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getConversationId(): ?Uuid
    {
        return $this->conversationId;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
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

    public function getGeneration(): ?string
    {
        return $this->generation;
    }

    public function getTurnId(): ?string
    {
        return $this->turnId;
    }
}
