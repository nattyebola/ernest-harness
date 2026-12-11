<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * A second cache point at the end of the system prompt (debt M2), for the calls that ask for the cache
 * (PromptCacheInputProcessor).
 *
 * The request's own point, at its last block, is never found again by the next turn: the context appended to the last
 * user message (date, work directory, terminal instructions) is gone from it once another message follows. The system
 * prompt, the tool before it and nothing else are the same for every turn and every conversation of a connector: with
 * their own point, they are read back from the cache from one turn to the next.
 *
 * Same message as symfony/ai's SystemMessageNormalizer, its text as one content block carrying "cache_control".
 * Wired into the OpenRouter platform's contract by OpenRouterContractPass; kept out of the application's serializer.
 */
#[Exclude]
final class CachedSystemMessageNormalizer implements NormalizerInterface
{
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        $options = $context[Contract::CONTEXT_OPTIONS] ?? [];

        // A Template left unrendered goes to symfony/ai's normalizer, as before.
        return $data instanceof SystemMessage && \is_string($data->getContent()) && \is_array($options) && isset($options['cache_control']);
    }

    public function getSupportedTypes(?string $format): array
    {
        // Not cacheable: the answer depends on the call's options.
        return [SystemMessage::class => false];
    }

    /**
     * @return array{role: string, content: list<array{type: 'text', text: string, cache_control: mixed}>}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        \assert($data instanceof SystemMessage && \is_string($data->getContent()));
        $options = $context[Contract::CONTEXT_OPTIONS] ?? [];
        \assert(\is_array($options));

        return [
            'role' => $data->getRole()->value,
            'content' => [['type' => 'text', 'text' => $data->getContent(), 'cache_control' => $options['cache_control']]],
        ];
    }
}
