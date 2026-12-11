<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * OpenRouter prices, as the API gives them: US dollars per token, as strings ("0.000001425").
 * They are the provider's list prices (OpenRouter adds nothing per token; its fee is on credit top-ups).
 * A negative price means "variable" (routers such as openrouter/auto).
 */
final readonly class OpenRouterPricing
{
    public function __construct(
        public string $prompt = '0',
        public string $completion = '0',
        #[SerializedName('input_cache_read')]
        public ?string $inputCacheRead = null,
    ) {
    }

    /**
     * What the harness reads of an API "pricing" object (OpenRouterPayloads).
     */
    public static function shape(): Assert\Collection
    {
        return new Assert\Collection(fields: [
            'prompt' => [new Assert\NotNull(), new Assert\Type('string')],
            'completion' => [new Assert\NotNull(), new Assert\Type('string')],
            'input_cache_read' => new Assert\Optional(new Assert\Type('string')),
        ], allowExtraFields: true);
    }

    public function isVariable(): bool
    {
        return (float) $this->prompt < 0 || (float) $this->completion < 0;
    }

    /** US dollars per million input tokens. */
    public function promptPerMillion(): float
    {
        return $this->perMillion($this->prompt);
    }

    /** US dollars per million output tokens. */
    public function completionPerMillion(): float
    {
        return $this->perMillion($this->completion);
    }

    /** US dollars per million input tokens read from the provider's cache; null: no cache price. */
    public function cacheReadPerMillion(): ?float
    {
        return null === $this->inputCacheRead ? null : $this->perMillion($this->inputCacheRead);
    }

    private function perMillion(string $perToken): float
    {
        // Rounded: "0.000001425" × 1e6 is 1.4249999… in floating point.
        return round((float) $perToken * 1_000_000, 6);
    }
}
