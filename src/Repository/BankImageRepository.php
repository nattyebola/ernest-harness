<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BankImage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankImage>
 */
class BankImageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankImage::class);
    }

    public function ofSubject(string $subject, string $locale): ?BankImage
    {
        return $this->find(BankImage::keyOf($subject, $locale));
    }
}
