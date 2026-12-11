<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Connector;
use App\Repository\ConnectorRepository;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The chat models offered to users: the connectors an admin set up (admin section "Connectors"), each with its model. A model is
 * named by its connector's key; the ai.yaml agent that serves it depends only on the connector's type.
 *
 * Single source of truth for the list: forms, admin, API and worker all go through here. A connector without a model
 * yet (an Ollama model still downloading, an OpenRouter connector just added) is not in the catalog.
 *
 * The model actually used by a call may differ from the connector's (an eval of another OpenRouter model): that one is
 * ModelSelection's answer.
 */
final readonly class ModelCatalog
{
    /**
     * @param ServiceProviderInterface<PlatformInterface> $platforms
     */
    public function __construct(
        private ConnectorRepository $connectors,
        #[AutowireLocator('ai.platform', indexAttribute: 'name')]
        private ServiceProviderInterface $platforms,
        private ConnectorBackends $backends,
    ) {
    }

    /**
     * @return list<string> connector keys, in the order the connectors were added
     */
    public function names(?ConnectorType $type = null): array
    {
        return array_values(array_map(
            static fn (Connector $connector): string => $connector->getKey(),
            array_filter($this->connectors->ordered(), static fn (Connector $connector): bool => null !== $connector->getModel() && (!$type instanceof ConnectorType || $connector->getType() === $type)),
        ));
    }

    public function has(string $name): bool
    {
        return null !== $this->connectors->findByKey($name)?->getModel();
    }

    public function connector(string $name): Connector
    {
        $connector = $this->connectors->findByKey($name);
        if (null === $connector?->getModel()) {
            throw new \InvalidArgumentException(\sprintf('Model "%s" not in the catalog (no such connector, or no model chosen for it).', $name));
        }

        return $connector;
    }

    public function typeOf(string $name): ConnectorType
    {
        return $this->connector($name)->getType();
    }

    public function isLocal(string $name): bool
    {
        return $this->typeOf($name)->isLocal();
    }

    /**
     * The ai.yaml agent that serves this model.
     */
    public function agentOf(string $name): string
    {
        return $this->typeOf($name)->agent();
    }

    /**
     * Model name at the provider (e.g. "qwen3:14b", "qwen/qwen4-max").
     *
     * @return non-empty-string
     */
    public function modelOf(string $name): string
    {
        $model = $this->connector($name)->getModel();

        return null === $model || '' === $model ? throw new \LogicException('A catalog connector has a model.') : $model;
    }

    /**
     * @return list<string> the OpenRouter providers the connector is pinned on (empty for Ollama)
     */
    public function providersOf(string $name): array
    {
        return $this->connector($name)->getProviders();
    }

    /**
     * What users see: the connector's pseudonym, else its model and provider.
     */
    public function labelOf(string $name): string
    {
        return $this->connector($name)->getDisplayName();
    }

    /**
     * What the admin and the console see: the pseudonym followed by the model and provider, else those alone.
     */
    public function adminLabelOf(string $name): string
    {
        return $this->connector($name)->getAdminLabel();
    }

    public function platformOf(string $name): PlatformInterface
    {
        return $this->platforms->get($this->platformNameOf($name));
    }

    public function platformNameOf(string $name): string
    {
        return $this->typeOf($name)->platform();
    }

    /**
     * The harness's default model: the connector an admin chose in the admin section "Connectors" (Connector::$default), else the
     * first OpenRouter one, else the first one; null when there is none. The console's model when none is named, and a
     * new conversation's first choice. A connector whose service is down (ConnectorBackends: Ollama stopped, no
     * OpenRouter key) is passed over: the next one in that order stands in for it.
     */
    public function defaultName(): ?string
    {
        $up = array_values(array_filter($this->connectors->ordered(), fn (Connector $connector): bool => null !== $connector->getModel() && $this->backends->isUp($connector->getType())));
        $chosen = array_find($up, static fn (Connector $connector): bool => $connector->isDefault())
            ?? array_find($up, static fn (Connector $connector): bool => ConnectorType::OpenRouter === $connector->getType())
            ?? $up[0] ?? null;

        return $chosen?->getKey();
    }

    /**
     * The first connector serving this model (several may: the same OpenRouter model on two providers).
     */
    public function nameForModel(string $model): ?string
    {
        return array_find($this->names(), fn (string $name): bool => $this->modelOf($name) === $model);
    }
}
