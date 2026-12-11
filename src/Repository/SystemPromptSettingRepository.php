<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SystemPromptSetting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SystemPromptSetting>
 */
class SystemPromptSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SystemPromptSetting::class);
    }

    /**
     * The admin's choice; null: none (the translated default).
     */
    public function current(): ?SystemPromptSetting
    {
        return $this->findOneBy([], ['id' => 'ASC']);
    }
}
