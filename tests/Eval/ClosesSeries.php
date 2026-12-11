<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Entity\EvalSeries;
use App\Repository\EvalSeriesRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Closes series as the worker and the page do (EvalSeriesRepository::close()): saved first if they are not yet.
 */
trait ClosesSeries
{
    private static function closeSeries(string $status, EvalSeries ...$series): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        array_walk($series, $entityManager->persist(...));
        $entityManager->flush();
        foreach ($series as $one) {
            self::getContainer()->get(EvalSeriesRepository::class)->close((int) $one->getId(), $status, new \DateTimeImmutable());
            $entityManager->refresh($one);
        }
    }
}
