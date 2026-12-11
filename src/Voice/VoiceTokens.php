<?php

declare(strict_types=1);

namespace App\Voice;

use App\Model\ConnectorType;
use App\Model\ModelCatalog;
use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterModelList;
use App\OpenRouter\OpenRouterPricing;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * A voice call's cost in tokens: the accounts share paid models in tokens, so a
 * voice call takes from the account's share the tokens its dollars would have bought from the conversation's model:
 * at its output price for a text read aloud, at its input price for a question spoken into the microphone (its pinned
 * provider's price, else the model's). A local model costs nothing per token: the default connector's price then,
 * else the first OpenRouter connector's.
 */
final readonly class VoiceTokens
{
    public function __construct(
        private ModelCatalog $catalog,
        private OpenRouterModelList $models,
    ) {
    }

    /**
     * A text read aloud: its cost at the output price.
     *
     * @param float  $cost      list price in US dollars, as OpenRouter bills it
     * @param string $connector the conversation's connector (ModelCatalog name)
     *
     * @return ?int null when no OpenRouter price is known (no OpenRouter connector, OpenRouter unreachable, variable price)
     */
    public function ofSpeech(float $cost, string $connector): ?int
    {
        return $this->of($cost, $connector, static fn (OpenRouterPricing $pricing): float => $pricing->completionPerMillion());
    }

    /**
     * A question spoken into the microphone: its cost at the input price.
     *
     * @param float  $cost      list price in US dollars, as OpenRouter bills it
     * @param string $connector the conversation's connector (ModelCatalog name)
     *
     * @return ?int null when no OpenRouter price is known
     */
    public function ofTranscription(float $cost, string $connector): ?int
    {
        return $this->of($cost, $connector, static fn (OpenRouterPricing $pricing): float => $pricing->promptPerMillion());
    }

    /**
     * @param \Closure(OpenRouterPricing): float $perMillion
     */
    private function of(float $cost, string $connector, \Closure $perMillion): ?int
    {
        $perToken = $this->price($this->pricedConnector($connector), $perMillion);

        return null === $perToken ? null : (int) round($cost / $perToken);
    }

    private function pricedConnector(string $connector): ?string
    {
        foreach ([$connector, $this->catalog->defaultName()] as $name) {
            if (null !== $name && $this->catalog->has($name) && ConnectorType::OpenRouter === $this->catalog->typeOf($name)) {
                return $name;
            }
        }

        return $this->catalog->names(ConnectorType::OpenRouter)[0] ?? null;
    }

    /**
     * US dollars per token; null when unknown or not positive.
     *
     * @param \Closure(OpenRouterPricing): float $perMillion
     */
    private function price(?string $connector, \Closure $perMillion): ?float
    {
        if (null === $connector) {
            return null;
        }
        $model = $this->catalog->modelOf($connector);
        $providers = $this->catalog->providersOf($connector);
        try {
            $pinned = array_find($this->models->endpoints($model), static fn (OpenRouterEndpoint $endpoint): bool => \in_array($endpoint->tag, $providers, true));
        } catch (ExceptionInterface|\InvalidArgumentException) {
            // OpenRouter unreachable, or the model left its catalogue: the model's own price, if it is still known.
            $pinned = null;
        }
        try {
            $pricing = $pinned->pricing ?? $this->models->find($model)?->pricing;
        } catch (ExceptionInterface) {
            return null;
        }
        if (!$pricing instanceof OpenRouterPricing || $pricing->isVariable()) {
            return null;
        }
        $perToken = $perMillion($pricing) / 1_000_000;

        return $perToken > 0 ? $perToken : null;
    }
}
