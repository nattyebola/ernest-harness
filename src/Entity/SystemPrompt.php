<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A system prompt the harness sent, kept by the hash of its text (App\SystemPrompt\SystemPrompts::remember()): what
 * turn_metrics and eval series refer to, so that a figure says which prompt it measured even after the admin changed
 * it. Written by an admin or by the translations, never by a user: keeping it breaks no "no text" rule.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'system_prompt')]
class SystemPrompt
{
    /** Length of a hash (SHA-256, hexadecimal). */
    public const int HASH_LENGTH = 64;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: self::HASH_LENGTH)]
        private string $hash,
        #[ORM\Column(type: Types::TEXT)]
        private string $text,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public static function hashOf(string $text): string
    {
        return hash('sha256', $text);
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
