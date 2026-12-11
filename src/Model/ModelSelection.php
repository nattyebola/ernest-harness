<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The connector, model and providers of the current model calls: single answer for the whole harness (agent call,
 * compaction summary, context window, sharing guard, metrics). ModelChoice names the connector and possible
 * overrides; the catalog gives the connector's own model and providers.
 *
 * Providers are pinned without fallback: another provider may serve a more quantized model, or at another price.
 */
final readonly class ModelSelection
{
    public function __construct(
        private ModelChoice $choice,
        private ModelCatalog $catalog,
    ) {
    }

    /**
     * The connector's key; null outside a call (nobody chose).
     */
    public function connector(): ?string
    {
        return $this->choice->connector();
    }

    public function type(): ?ConnectorType
    {
        $connector = $this->connector();

        return null !== $connector && $this->catalog->has($connector) ? $this->catalog->typeOf($connector) : null;
    }

    /**
     * The model to call; null when no connector is chosen or it left the catalog (deleted, no model).
     */
    public function model(): ?string
    {
        $connector = $this->connector();
        if (null === $connector || !$this->catalog->has($connector)) {
            return null;
        }

        return $this->choice->model() ?? $this->catalog->modelOf($connector);
    }

    /**
     * The connector a model is called through: the current call's connector when it is the current model (its model
     * may be another one, for an eval), else the first connector serving it; null when none does.
     */
    public function connectorFor(string $model): ?string
    {
        return $this->model() === $model ? $this->connector() : $this->catalog->nameForModel($model);
    }

    /**
     * @return list<string> OpenRouter provider slugs in order of preference; empty: OpenRouter's own routing (always
     *                      for Ollama)
     */
    public function providers(): array
    {
        $connector = $this->connector();
        if (null === $connector || !$this->catalog->has($connector) || ConnectorType::OpenRouter !== $this->catalog->typeOf($connector)) {
            return [];
        }
        if ([] !== $this->choice->providers()) {
            return $this->choice->providers();
        }

        // Another model than the connector's: its pinned providers may not serve it.
        return null === $this->choice->model() ? $this->catalog->providersOf($connector) : [];
    }
}
