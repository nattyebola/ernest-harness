<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ConversationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\String\CodePointString;
use Symfony\Component\Uid\UuidV7;

use function Symfony\Component\Clock\now;

/**
 * Relational metadata of a conversation: who owns it, its title, its dates.
 *
 * The messages themselves stay in the MessageStore (ai_conversations table, as JSON),
 * under the same UUID v7 identifier. The two tables are deliberately separate:
 * the store is managed by symfony/ai, this entity by the application.
 */
#[ORM\Entity(repositoryClass: ConversationRepository::class)]
#[ORM\Index(columns: ['owner_id', 'updated_at'])]
class Conversation
{
    /** Longest title, in characters: longer ones are cut with an ellipsis (first message), or refused (rename). */
    public const int TITLE_LENGTH = 120;

    #[ORM\Column(length: self::TITLE_LENGTH)]
    private string $title;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidType::NAME, unique: true)]
        // UUID v7 (time-ordered): the identifier type the MessageStore requires.
        private UuidV7 $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $owner,
        string $title,
        /** The connector's key (ModelCatalog name); the column keeps its name from the time of one agent per model. */
        #[ORM\Column(name: 'agent', length: 64)]
        private string $connector,
    ) {
        $this->title = $this->title($title);
        $this->createdAt = now();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): UuidV7
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getConnector(): string
    {
        return $this->connector;
    }

    /**
     * The owner's own title (ConversationTitle). Does not touch updatedAt: the list stays ordered by activity.
     */
    public function rename(string $title): void
    {
        $this->title = $this->title($title);
    }

    /**
     * Switches to another model (the previous one was turned off or removed): the stored history is reused as is.
     */
    public function changeConnector(string $connector): void
    {
        $this->connector = $connector;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): void
    {
        $this->updatedAt = now();
    }

    /**
     * Cut in code points, as the column and the rename form count them: in graphemes (u()), a title of emoji or
     * flags would hold twice as many and no longer fit.
     */
    private function title(string $title): string
    {
        return new CodePointString($title)->trim()->truncate(self::TITLE_LENGTH, '…')->toString();
    }
}
