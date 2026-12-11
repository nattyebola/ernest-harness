<?php

declare(strict_types=1);

namespace App\Entity;

use App\Model\ConnectorType;
use App\Repository\ConnectorRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A model offered to the users, as an admin set it up in the admin section "Connectors": its type (OpenRouter or the local Ollama),
 * the model chosen for it, and, for OpenRouter, the provider it is pinned on (no fallback). Several connectors of each
 * type may exist. Its key (the id, as a string) is what conversations, accounts and eval series refer to.
 *
 * A connector without a model yet (just added, or its first Ollama model still downloading) is not offered:
 * ModelCatalog lists only those with a model. An Ollama connector keeps its model while the next one downloads
 * ($pendingModel), then switches (OllamaPullHandler, in one conditional UPDATE: a cancel made meanwhile wins).
 */
#[ORM\Entity(repositoryClass: ConnectorRepository::class)]
class Connector
{
    /** Longest voice id kept: a speech connector's ($voice) and an account's choice (User::$voice). */
    public const int VOICE_LENGTH = 120;

    /** Longest pseudonym: fits on one line in the composer's menu and the conversation's header at 375 px. */
    public const int PSEUDONYM_LENGTH = 40;

    /** $failure of a downloaded model that cannot use tools (the terminal sends run_command). */
    public const string NO_TOOLS = 'no_tools';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $model = null;

    /**
     * Chat connector only: the name users see instead of the model's, unique among the chat
     * connectors (case ignored, Connectors::rename()); null: the technical name. The admin sees both.
     */
    #[ORM\Column(length: self::PSEUDONYM_LENGTH, nullable: true)]
    private ?string $pseudonym = null;

    /**
     * OpenRouter provider slugs, in order of preference; empty: OpenRouter's own routing (and always for Ollama).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $providers = [];

    /** Ollama: the model being downloaded to replace (or give) the connector's; null when none. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $pendingModel = null;

    /** Ollama: why the last download failed (Ollama's message, or NO_TOOLS); null after a success. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $failure = null;

    /**
     * The harness's default model (one connector at most, Connectors::makeDefault()): agent:chat, agent:ping and
     * eval:run without --connector, and the model a new conversation starts with when the account may use it.
     */
    #[ORM\Column(name: 'is_default', options: ['default' => false])]
    private bool $default = false;

    /** Global switch: off, the connector is offered to nobody (and its local model leaves the GPU). */
    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    /** Speech connector only: the voice an account gets until it picks another one of the model's; null otherwise. */
    #[ORM\Column(length: self::VOICE_LENGTH, nullable: true)]
    private ?string $voice = null;

    /** Chat connector only: its own system prompt, above the global one (App\SystemPrompt\SystemPrompts). */
    #[ORM\Embedded(class: SystemPromptOverride::class, columnPrefix: 'system_prompt_')]
    private SystemPromptOverride $systemPrompt;

    public function __construct(
        #[ORM\Column(length: 16, enumType: ConnectorType::class)]
        private ConnectorType $type,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        /** Email of the admin who changed it last. */
        #[ORM\Column(length: 180)]
        private string $updatedBy,
    ) {
        $this->systemPrompt = new SystemPromptOverride();
    }

    public function getSystemPrompt(): SystemPromptOverride
    {
        return $this->systemPrompt;
    }

    /**
     * @param array<string, string> $texts locale => text
     *
     * @throws \InvalidArgumentException ticked without any text
     */
    public function overrideSystemPrompt(bool $overridden, array $texts, \DateTimeImmutable $at, string $by): void
    {
        $this->systemPrompt->change($overridden, $texts);
        $this->changed($at, $by);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * What conversations, accounts and eval series store to refer to this connector.
     */
    public function getKey(): string
    {
        return (string) ($this->id ?? throw new \LogicException('Connector not saved yet.'));
    }

    public function getType(): ConnectorType
    {
        return $this->type;
    }

    public function getModel(): ?string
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

    /**
     * The technical name: the model, then the providers that serve it (two connectors may share a model).
     */
    public function getLabel(): string
    {
        return ($this->model ?? '').([] === $this->providers ? '' : ' · '.implode(', ', $this->providers));
    }

    public function getPseudonym(): ?string
    {
        return $this->pseudonym;
    }

    /**
     * What users see: the pseudonym, else the technical name.
     */
    public function getDisplayName(): string
    {
        return $this->pseudonym ?? $this->getLabel();
    }

    /**
     * What the admin sees: the pseudonym followed by the technical name, else the technical name alone.
     */
    public function getAdminLabel(): string
    {
        return null === $this->pseudonym ? $this->getLabel() : \sprintf('%s (%s)', $this->pseudonym, $this->getLabel());
    }

    /**
     * Checked by Connectors::rename() (length, uniqueness); null gives the technical name back.
     */
    public function rename(?string $pseudonym, \DateTimeImmutable $at, string $by): void
    {
        $this->pseudonym = $pseudonym;
        $this->changed($at, $by);
    }

    /**
     * @param list<string> $providers
     */
    public function choose(string $model, array $providers, \DateTimeImmutable $at, string $by): void
    {
        $this->model = $model;
        $this->providers = $providers;
        $this->changed($at, $by);
    }

    public function getVoice(): ?string
    {
        return $this->voice;
    }

    /**
     * A speech connector's model, its provider and the voice accounts get by default.
     *
     * @param list<string> $providers
     */
    public function chooseVoice(string $model, array $providers, ?string $voice, \DateTimeImmutable $at, string $by): void
    {
        $this->voice = $voice;
        $this->choose($model, $providers, $at, $by);
    }

    /**
     * Voice connectors are never deleted: they are turned off instead.
     */
    public function isDeletable(): bool
    {
        return !$this->type->isVoice();
    }

    public function getPendingModel(): ?string
    {
        return $this->pendingModel;
    }

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function startDownload(string $model, \DateTimeImmutable $at, string $by): void
    {
        $this->pendingModel = $model;
        $this->failure = null;
        $this->changed($at, $by);
    }

    /**
     * The admin gave up waiting (a worker restarted during the download never finishes it): the worker leaves the
     * connector alone if it is still downloading, and deletes what it downloaded.
     */
    public function cancelDownload(\DateTimeImmutable $at, string $by): void
    {
        $this->pendingModel = null;
        $this->changed($at, $by);
    }

    public function isDefault(): bool
    {
        return $this->default;
    }

    public function setDefault(bool $default, \DateTimeImmutable $at, string $by): void
    {
        $this->default = $default;
        $this->changed($at, $by);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function enable(bool $enabled, \DateTimeImmutable $at, string $by): void
    {
        $this->enabled = $enabled;
        $this->changed($at, $by);
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): string
    {
        return $this->updatedBy;
    }

    private function changed(\DateTimeImmutable $at, string $by): void
    {
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }
}
