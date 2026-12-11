<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SystemPromptSettingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The global override of the system prompt, chosen on the admin page "System prompt" (a single row; none: the
 * translated default for every connector without its own override). Read through App\SystemPrompt\SystemPrompts.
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

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): string
    {
        return $this->updatedBy;
    }
}
