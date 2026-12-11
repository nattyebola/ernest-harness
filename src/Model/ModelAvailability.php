<?php

declare(strict_types=1);

namespace App\Model;

use App\Chat\TurnStopper;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Who may use which model. Two levels, both must pass:
 *  1. global: an admin turns a connector off or on for everyone (Connector::$enabled), and its service answers
 *     (ConnectorBackends: a stopped Ollama or a missing OpenRouter key takes its connectors away);
 *  2. per user: exception on the account, otherwise the default rule (local allowed, online refused,
 *     since an online model costs money and must be granted explicitly).
 */
final readonly class ModelAvailability
{
    public function __construct(
        private ModelCatalog $catalog,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private OllamaMemory $ollama,
        private TurnStopper $stopper,
        private ConnectorBackends $backends,
    ) {
    }

    /**
     * Turned on by the admins AND its service can answer (ConnectorBackends: Ollama running, an OpenRouter key set).
     */
    public function isEnabled(string $name): bool
    {
        if (!$this->catalog->has($name)) {
            return false;
        }
        $connector = $this->catalog->connector($name);

        return $connector->isEnabled() && $this->backends->isUp($connector->getType());
    }

    /**
     * @param string $by email of the admin
     */
    public function setEnabled(string $name, bool $enabled, string $by): void
    {
        if (!$this->catalog->has($name)) {
            throw new \InvalidArgumentException(\sprintf('Unknown model "%s".', $name));
        }

        $this->catalog->connector($name)->enable($enabled, $this->clock->now(), $by);
        $this->entityManager->flush();

        if ($enabled) {
            return;
        }
        // Its turns stop too, queued or running: the model is no longer offered, and a running turn would
        // otherwise keep calling it until its end.
        $this->stopper->stopTurnsOn($name);
        // Turning a local model off also frees the VRAM at once (otherwise Ollama waits 5 minutes).
        if (ConnectorType::Ollama === $this->catalog->typeOf($name)) {
            $this->ollama->unload($this->catalog->modelOf($name));
        }
    }

    public function isAllowedFor(User $user, string $name): bool
    {
        return $user->modelAccess($name) ?? $this->catalog->isLocal($name);
    }

    public function isAvailableFor(User $user, string $name): bool
    {
        return $this->catalog->has($name) && $this->isEnabled($name) && $this->isAllowedFor($user, $name);
    }

    /**
     * @return list<string> in catalog order
     */
    public function availableFor(User $user): array
    {
        return array_values(array_filter($this->catalog->names(), fn (string $name): bool => $this->isAvailableFor($user, $name)));
    }

    /**
     * @return list<string>
     */
    public function allowedFor(User $user): array
    {
        return array_values(array_filter($this->catalog->names(), fn (string $name): bool => $this->isAllowedFor($user, $name)));
    }

    /**
     * Replaces the account's permissions: every catalog model gets an explicit decision.
     *
     * @param list<string> $allowed
     */
    public function setAllowedFor(User $user, array $allowed): void
    {
        $unknown = array_diff($allowed, $this->catalog->names());
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Unknown model(s): %s.', implode(', ', $unknown)));
        }

        $access = [];
        foreach ($this->catalog->names() as $name) {
            $access[$name] = \in_array($name, $allowed, true);
        }
        $user->setModelAccess($access);
    }
}
