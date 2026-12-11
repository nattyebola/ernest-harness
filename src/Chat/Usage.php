<?php

declare(strict_types=1);

namespace App\Chat;

use App\OpenRouter\OpenRouterBilling;
use App\OpenRouter\OpenRouterResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * What model calls cost: tokens (any model) and US dollars (OpenRouter's exact cost, list price, and what it really
 * costs with the top-up fee and VAT, OpenRouterBilling). A turn's (its bubble's "$") or a conversation's (the
 * composer's "$"). No cost: a local model, tokens only.
 */
final readonly class Usage
{
    public function __construct(
        public int $calls,
        public ?int $promptTokens,
        public ?int $completionTokens,
        public ?int $cachedTokens,
        public ?float $cost,
        public ?float $realCost,
    ) {
    }

    /**
     * One model call, from what is stored with its answer; null when it reports nothing (an old message).
     */
    public static function of(AssistantMessage $message, OpenRouterBilling $billing): ?self
    {
        $metadata = $message->getMetadata();
        $tokens = $metadata->get('token_usage');
        $tokens = $tokens instanceof TokenUsageInterface ? $tokens : null;
        $openRouter = $metadata->get(OpenRouterResultConverter::METADATA);
        $cost = \is_array($openRouter) && \is_float($openRouter['cost'] ?? null) ? $openRouter['cost'] : null;
        if (!$tokens instanceof TokenUsageInterface && null === $cost) {
            return null;
        }

        return new self(1, $tokens?->getPromptTokens(), $tokens?->getCompletionTokens(), $tokens?->getCachedTokens(), $cost, null === $cost ? null : $billing->real($cost));
    }

    /**
     * True when the calls cost money (a paid model): only then does the page show a "$" (none for a local
     * model).
     */
    public function hasCost(): bool
    {
        return null !== $this->realCost;
    }

    /**
     * Tokens sent and received (cached included); null when the provider reported none.
     */
    public function tokens(): ?int
    {
        return null === $this->promptTokens && null === $this->completionTokens ? null : ($this->promptTokens ?? 0) + ($this->completionTokens ?? 0);
    }

    /**
     * Both together: a figure unknown on both sides stays unknown.
     */
    public function plus(self $other): self
    {
        $sum = static fn (int|float|null $a, int|float|null $b): int|float|null => null === $a && null === $b ? null : ($a ?? 0) + ($b ?? 0);

        return new self(
            $this->calls + $other->calls,
            $this->int($sum($this->promptTokens, $other->promptTokens)),
            $this->int($sum($this->completionTokens, $other->completionTokens)),
            $this->int($sum($this->cachedTokens, $other->cachedTokens)),
            $this->float($sum($this->cost, $other->cost)),
            $this->float($sum($this->realCost, $other->realCost)),
        );
    }

    private function int(int|float|null $value): ?int
    {
        return null === $value ? null : (int) $value;
    }

    private function float(int|float|null $value): ?float
    {
        return null === $value ? null : (float) $value;
    }
}
