<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SystemPromptSettingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The admin page "System prompt" (a single row): the global override of the system prompt (none: the translated default
 * for every connector without its own override), and the instructions added after whichever prompt applies. Read through App\SystemPrompt\SystemPrompts.
 */
#[ORM\Entity(repositoryClass: SystemPromptSettingRepository::class)]
class SystemPromptSetting
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Embedded(class: SystemPromptOverride::class, columnPrefix: 'system_prompt_')]
    private SystemPromptOverride $override;

    /** @var array<string, string>|null locale => text added to the prompt; null: never set */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $additions = null;

    public function __construct(
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        /** Email of the admin who changed it last. */
        #[ORM\Column(length: 180)]
        private string $updatedBy,
    ) {
        $this->override = new SystemPromptOverride();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSystemPrompt(): SystemPromptOverride
    {
        return $this->override;
    }

    /**
     * @param array<string, string> $texts locale => text
     */
    public function change(bool $overridden, array $texts, \DateTimeImmutable $at, string $by): void
    {
        $this->override->change($overridden, $texts);
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }

    /**
     * @return array<string, string> locale => text, as typed (blank ones included)
     */
    public function getAdditions(): array
    {
        return $this->additions ?? [];
    }

    /**
     * What is added to the prompt in this language; null: nothing.
     */
    public function additionFor(string $locale): ?string
    {
        $text = trim($this->additions[$locale] ?? '');

        return '' === $text ? null : $text;
    }

    /**
     * @param array<string, string> $texts locale => text, all blank for none
     */
    public function add(array $texts, \DateTimeImmutable $at, string $by): void
    {
        $this->additions = $texts;
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): string
    {
        return $this->updatedBy;
    }
}
