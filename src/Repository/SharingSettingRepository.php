<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SharingSetting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SharingSetting>
 */
class SharingSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SharingSetting::class);
    }

    /**
     * The admin's choice; null: none (configuration defaults).
     */
    public function current(): ?SharingSetting
    {
        return $this->findOneBy([], ['id' => 'ASC']);
    }
}
