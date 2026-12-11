<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An override of the system prompt (agent.assistant.system), per language: the global one (SystemPromptSetting) or a
 * connector's (Connector::$systemPrompt). Unticked, its texts are kept (an admin switches between two prompts without
 * typing them again) but none applies. A language without text takes the level above: the global override, then the
 * translated default (App\SystemPrompt\SystemPrompts).
 */
#[ORM\Embeddable]
class SystemPromptOverride
{
    /** Longest text kept for one language. */
    public const int MAX_LENGTH = 20_000;

    #[ORM\Column(options: ['default' => false])]
    private bool $overridden = false;

    /** @var array<string, string>|null locale => text; null: never set */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $texts = null;

    public function isOverridden(): bool
    {
        return $this->overridden;
    }

    /**
     * @return array<string, string> locale => text, as typed (blank ones included)
     */
    public function getTexts(): array
    {
        return $this->texts ?? [];
    }

    /**
     * The text for this language when the override applies; null: the level above applies.
     */
    public function textFor(string $locale): ?string
    {
        $text = $this->texts[$locale] ?? '';

        return $this->overridden && '' !== trim($text) ? $text : null;
    }

    /**
     * @param array<string, string> $texts locale => text
     *
     * @throws \InvalidArgumentException ticked without any text: an empty system prompt is not offered
     */
    public function change(bool $overridden, array $texts): void
    {
        if ($overridden && [] === array_filter($texts, static fn (string $text): bool => '' !== trim($text))) {
            throw new \InvalidArgumentException('An override needs a text in one language at least.');
        }
        $this->overridden = $overridden;
        $this->texts = $texts;
    }
}
