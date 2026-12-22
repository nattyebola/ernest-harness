<?php

declare(strict_types=1);

namespace App\Model;

use Symfony\Contracts\Service\ResetInterface;

/**
 * The connector of the current model calls, and possibly another model or other providers to use instead of its own
 * (evals: agent:chat / eval:run --model / --provider on an OpenRouter connector, a series queued for a model of the
 * OpenRouter page, a queued series keeping the model it was queued with). Set by TurnRunner for its turn when nobody
 * chose before, or by the caller beforehand (console, evals); read through ModelSelection.
 *
 * State in a shared service: set and cleared by the caller, reset() as a safety net for long-running processes.
 */
final class ModelChoice implements ResetInterface
{
    private ?string $connector = null;
    private ?string $model = null;
    /** @var list<string> */
    private array $providers = [];
    /** @var array<string, string>|null locale => system prompt frozen for these calls (an eval series); null: none */
    private ?array $systemPrompts = null;
    /** @var array<string, string>|null locale => additional instructions of these calls; null: the admins' */
    private ?array $additions = null;

    /**
     * @param string       $connector the connector's key (ModelCatalog name)
     * @param string|null  $model     another model of the same OpenRouter connector type; null: the connector's own
     * @param list<string> $providers OpenRouter provider slugs, in order of preference; empty: the connector's own when
     *                                the model is its own, OpenRouter's routing otherwise
     */
    public function choose(string $connector, ?string $model = null, array $providers = []): void
    {
        $this->connector = $connector;
        $this->model = null === $model || '' === $model ? null : $model;
        $this->providers = $providers;
    }

    public function connector(): ?string
    {
        return $this->connector;
    }

    public function model(): ?string
    {
        return $this->model;
    }

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * The system prompts an eval series froze when it was queued, used instead of the admin's current ones
     * (App\SystemPrompt\SystemPrompts): a change on the page "System prompt" during a series would mix two prompts.
     *
     * @param array<string, string> $byLocale  locale => text, without the additional instructions
     * @param array<string, string> $additions locale => additional instructions; empty: none, whatever the admins wrote
     */
    public function freezeSystemPrompts(array $byLocale, array $additions = []): void
    {
        $this->systemPrompts = $byLocale;
        $this->additions = $additions;
    }

    /**
     * Additional instructions a scenario gives (Eval\Step\AdditionsFrom), instead of the series' until the next trial,
     * which freezes the series' again.
     *
     * @param array<string, string> $additions locale => text
     */
    public function replaceAdditions(array $additions): void
    {
        $this->additions = $additions;
    }

    /**
     * @return array<string, string>|null locale => text; null: the admins'
     */
    public function additions(): ?array
    {
        return $this->additions;
    }

    /**
     * @return array<string, string>|null locale => text; null: nothing frozen
     */
    public function systemPrompts(): ?array
    {
        return $this->systemPrompts;
    }

    public function reset(): void
    {
        $this->connector = null;
        $this->model = null;
        $this->providers = [];
        $this->systemPrompts = null;
        $this->additions = null;
    }
}
