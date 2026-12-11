<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Connector;
use App\Model\ConnectorType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The chat connectors (ordered(), findByKey()) and, apart, the two voice connectors (voice()). A voice connector is
 * never returned as a chat one: a conversation, an account or an eval series can never point to it.
 *
 * @extends ServiceEntityRepository<Connector>
 */
class ConnectorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Connector::class);
    }

    /**
     * @return list<Connector> the chat connectors, in the order they were added
     */
    public function ordered(): array
    {
        return $this->findBy(['type' => ConnectorType::chat()], ['id' => 'ASC']);
    }

    /**
     * A chat connector by its key; null for an unknown key or a voice connector.
     */
    public function findByKey(string $key): ?Connector
    {
        $connector = 1 === preg_match('/^[1-9]\d{0,17}$/', $key) ? $this->find((int) $key) : null;

        return $connector?->getType()->isVoice() ? null : $connector;
    }

    /**
     * The voice connector of this type; the oldest one if two were created at the same time (VoiceConnectors).
     */
    public function voice(ConnectorType $type): ?Connector
    {
        if (!$type->isVoice()) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a voice type.', $type->value));
        }

        return $this->findOneBy(['type' => $type], ['id' => 'ASC']);
    }
}
