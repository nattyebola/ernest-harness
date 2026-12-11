<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Connector;
use App\Model\ConnectorType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Connectors for a kernel test (the catalog of models lives in the database): each helper adds one with its model and
 * returns its key, the name conversations, accounts and series store. Each test starts with an empty catalog (its
 * own fresh database, App\Tests\Isolation\TestFiles).
 */
trait UsesConnectors
{
    /**
     * @param list<string> $providers
     */
    protected static function addConnector(ConnectorType $type, ?string $model, array $providers = [], bool $enabled = true): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connector = new Connector($type, new \DateTimeImmutable(), 'admin@example.com');
        if (null !== $model) {
            $connector->choose($model, $providers, new \DateTimeImmutable(), 'admin@example.com');
        }
        $connector->enable($enabled, new \DateTimeImmutable(), 'admin@example.com');
        $entityManager->persist($connector);
        $entityManager->flush();

        return $connector->getKey();
    }

    protected static function ollama(string $model = 'qwen3:14b', bool $enabled = true): string
    {
        return self::addConnector(ConnectorType::Ollama, $model, [], $enabled);
    }

    /**
     * @param list<string> $providers
     */
    protected static function openRouter(string $model = 'qwen/qwen4-max', array $providers = ['alibaba'], bool $enabled = true): string
    {
        return self::addConnector(ConnectorType::OpenRouter, $model, $providers, $enabled);
    }
}
