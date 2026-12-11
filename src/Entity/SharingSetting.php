<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SharingSettingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The instance's limits chosen by an admin (a single row; none: the app.sharing defaults). Read through
 * App\Sharing\Sharing.
 *
 *  - monthlyTokens: the envelope of tokens the accounts share each month, split by their shares (User::$tokenShares);
 *  - turnTokens: what one turn may use at most (a model that loops);
 *  - monthlyDollars: what the whole harness may spend each month, real price (fee and VAT included): the safety net
 *    for a model change, since tokens do not bound dollars. Admin only.
 */
#[ORM\Entity(repositoryClass: SharingSettingRepository::class)]
class SharingSetting
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        private int $monthlyTokens,
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        private int $turnTokens,
        #[ORM\Column(type: Types::FLOAT)]
        #[Assert\PositiveOrZero]
        private float $monthlyDollars,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        /** Email of the admin who chose. */
        #[ORM\Column(length: 180)]
        private string $updatedBy,
    ) {
    }

    public function change(int $monthlyTokens, int $turnTokens, float $monthlyDollars, \DateTimeImmutable $at, string $by): void
    {
        $this->monthlyTokens = $monthlyTokens;
        $this->turnTokens = $turnTokens;
        $this->monthlyDollars = $monthlyDollars;
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMonthlyTokens(): int
    {
        return $this->monthlyTokens;
    }

    public function getTurnTokens(): int
    {
        return $this->turnTokens;
    }

    public function getMonthlyDollars(): float
    {
        return $this->monthlyDollars;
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
