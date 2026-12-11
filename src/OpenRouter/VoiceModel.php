<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * A speech or transcription model of OpenRouter's catalogue, with the providers serving it and, for speech, the
 * voices each provider publishes (OpenRouterVoiceModels).
 */
final readonly class VoiceModel
{
    /**
     * @param array<string, array{name: string, voices: list<string>}> $providers by provider slug ("mistral/eu")
     * @param VoicePrice|null                                          $price     the model's price at OpenRouter (its
     *                                                                            providers' may differ); null: unknown
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $providers,
        public ?VoicePrice $price = null,
    ) {
    }

    /**
     * Builds one from an entry of GET /api/v1/audio/{speech,transcriptions}/models; null when the entry has no id.
     *
     * @param array<mixed>              $raw
     * @param array<string, VoicePrice> $prices by model id
     */
    public static function fromApi(array $raw, array $prices = []): ?self
    {
        if (!\is_string($raw['id'] ?? null)) {
            return null;
        }
        $providers = [];
        foreach (\is_array($raw['endpoints'] ?? null) ? $raw['endpoints'] : [] as $endpoint) {
            if (\is_array($endpoint) && \is_string($endpoint['provider_slug'] ?? null)) {
                $providers[$endpoint['provider_slug']] = [
                    'name' => \is_string($endpoint['provider_name'] ?? null) ? $endpoint['provider_name'] : $endpoint['provider_slug'],
                    'voices' => self::voices($endpoint),
                ];
            }
        }

        return new self($raw['id'], \is_string($raw['name'] ?? null) ? $raw['name'] : $raw['id'], $providers, $prices[$raw['id']] ?? null);
    }

    /**
     * What fromApi() reads of an entry (OpenRouterPayloads); the voices are optional (none for transcription).
     */
    public static function shape(): Assert\Collection
    {
        return new Assert\Collection(fields: [
            'id' => [new Assert\NotNull(), new Assert\Type('string')],
            'name' => [new Assert\NotNull(), new Assert\Type('string')],
            'endpoints' => [new Assert\NotNull(), new Assert\Type('list'), new Assert\All(new Assert\Collection(fields: [
                'provider_slug' => [new Assert\NotNull(), new Assert\Type('string')],
                'provider_name' => [new Assert\NotNull(), new Assert\Type('string')],
            ], allowExtraFields: true))],
        ], allowExtraFields: true);
    }

    /**
     * @return list<string> the voices this provider publishes for the model (empty: none published, or transcription)
     */
    public function voicesOf(string $provider): array
    {
        return $this->providers[$provider]['voices'] ?? [];
    }

    /**
     * output_modalities[0].supported_parameters.voice.values of an endpoint.
     *
     * @param array<mixed> $endpoint
     *
     * @return list<string>
     */
    private static function voices(array $endpoint): array
    {
        $outputs = $endpoint['output_modalities'] ?? null;
        $output = \is_array($outputs) && \is_array($outputs[0] ?? null) ? $outputs[0] : [];
        $parameters = \is_array($output['supported_parameters'] ?? null) ? $output['supported_parameters'] : [];
        $voice = \is_array($parameters['voice'] ?? null) ? $parameters['voice'] : [];
        $values = \is_array($voice['values'] ?? null) ? $voice['values'] : [];

        return array_values(array_filter($values, \is_string(...)));
    }
}
