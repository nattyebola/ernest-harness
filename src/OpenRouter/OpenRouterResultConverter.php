<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The generic chat completions converter, plus what OpenRouter adds to its answers: the exact cost of the call
 * (usage.cost, US dollars at list price), the provider that served it and the generation id.
 *
 * Put in place by OpenRouterBillingListener (ResultEvent), one per call; the values land in the result metadata under
 * METADATA, then in the stored assistant message (symfony/ai copies a round's metadata onto its message).
 *
 * A stream also gives its generation id at its first chunk (STARTED): ModelCallRecorder writes the call's row then, so
 * that a stream cut before its last chunk, the only one with the cost, still gets it later.
 */
final class OpenRouterResultConverter extends ResultConverter
{
    public const string METADATA = 'openrouter';
    /** Result metadata of a stream, from its first chunk: array{generation: string, provider: string|null}. */
    public const string STARTED = 'openrouter_started';

    private bool $started = false;

    public function __construct(
        private readonly OpenRouterPayloads $payloads,
    ) {
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        $converted = parent::convert($result, $options);

        // Streamed answers carry the usage on their last chunk: yieldChunkMetadata() below.
        if (!($options['stream'] ?? false)) {
            $data = $result->getData();
            $this->payloads->check('POST /chat/completions', $data, $this->usageShape());
            $billing = self::billing($data);
            if (null !== $billing) {
                $converted->getMetadata()->add(self::METADATA, $billing);
            }
        }

        return $converted;
    }

    /**
     * @param array<mixed> $data a decoded answer or stream chunk
     *
     * @return array{cost: float, provider: string|null, generation: string|null}|null null: no cost in it
     */
    public static function billing(array $data): ?array
    {
        $usage = $data['usage'] ?? null;
        $cost = \is_array($usage) ? $usage['cost'] ?? null : null;
        if (!\is_int($cost) && !\is_float($cost)) {
            return null;
        }

        return [
            'cost' => (float) $cost,
            'provider' => \is_string($data['provider'] ?? null) ? $data['provider'] : null,
            'generation' => \is_string($data['id'] ?? null) ? $data['id'] : null,
        ];
    }

    /**
     * Extension point of the generic converter for a provider's own payload (symfony/ai: "promoted to result
     * metadata and skipped from the visible stream").
     */
    protected function yieldChunkMetadata(array $data): \Generator
    {
        if (!$this->started && \is_string($data['id'] ?? null)) {
            $this->started = true;
            yield new MetadataDelta(self::STARTED, ['generation' => $data['id'], 'provider' => \is_string($data['provider'] ?? null) ? $data['provider'] : null]);
        }
        // Only the chunk with the usage (the last one) carries the cost; others may hold "usage": null.
        if (\is_array($data['usage'] ?? null)) {
            $this->payloads->check('POST /chat/completions (stream)', $data, $this->usageShape());
        }
        $billing = self::billing($data);
        if (null !== $billing) {
            yield new MetadataDelta(self::METADATA, $billing);
        }
    }

    /**
     * What the harness reads of an answer's billing (OpenRouterPayloads): its exact cost.
     */
    private function usageShape(): Assert\Collection
    {
        return new Assert\Collection(fields: [
            'usage' => [new Assert\NotNull(), new Assert\Collection(fields: [
                'cost' => [new Assert\NotNull(), new Assert\Type('number')],
            ], allowExtraFields: true)],
        ], allowExtraFields: true);
    }
}
