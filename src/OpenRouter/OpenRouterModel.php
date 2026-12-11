<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One model of the OpenRouter catalogue (GET /api/v1/models), as the harness uses it.
 */
final readonly class OpenRouterModel
{
    /**
     * @param list<string> $inputModalities     "text", "image", "file", "audio", "video"…
     * @param list<string> $outputModalities    "text", "image", "audio"… (OpenRouter adds new ones without notice)
     * @param list<string> $supportedParameters request parameters at least one provider accepts ("tools", "reasoning"…)
     */
    public function __construct(
        public string $id,
        public string $name,
        #[SerializedName('context_length')]
        public ?int $contextLength = null,
        #[SerializedPath('[architecture][input_modalities]')]
        public array $inputModalities = [],
        #[SerializedPath('[architecture][output_modalities]')]
        public array $outputModalities = [],
        #[SerializedName('supported_parameters')]
        public array $supportedParameters = [],
        /** Prices of the cheapest provider (each provider has its own: OpenRouterEndpoint). */
        public OpenRouterPricing $pricing = new OpenRouterPricing(),
        /** Artificial Analysis Intelligence Index, relayed by OpenRouter (attribution required when shown). */
        #[SerializedPath('[benchmarks][artificial_analysis][intelligence_index]')]
        public ?float $intelligenceIndex = null,
        /** Unix timestamp of the model's arrival on OpenRouter. */
        public int $created = 0,
    ) {
    }

    /**
     * What the harness reads of an entry of GET /api/v1/models (OpenRouterPayloads): the constructor's fields. A
     * nullable field must still be there; the benchmarks may be absent.
     */
    public static function shape(): Assert\Collection
    {
        $list = [new Assert\NotNull(), new Assert\Type('list')];

        return new Assert\Collection(fields: [
            'id' => [new Assert\NotNull(), new Assert\Type('string')],
            'name' => [new Assert\NotNull(), new Assert\Type('string')],
            'context_length' => new Assert\Type('int'),
            'architecture' => [new Assert\NotNull(), new Assert\Collection(fields: [
                'input_modalities' => $list,
                'output_modalities' => $list,
            ], allowExtraFields: true)],
            'supported_parameters' => $list,
            'pricing' => [new Assert\NotNull(), OpenRouterPricing::shape()],
            'benchmarks' => new Assert\Optional(new Assert\Collection(fields: [
                'artificial_analysis' => new Assert\Optional(new Assert\Collection(fields: [
                    'intelligence_index' => new Assert\Type('number'),
                ], allowExtraFields: true)),
            ], allowExtraFields: true)),
            'created' => [new Assert\NotNull(), new Assert\Type('int')],
        ], allowExtraFields: true);
    }

    public function supports(string $parameter): bool
    {
        return \in_array($parameter, $this->supportedParameters, true);
    }

    /**
     * Usable by the harness: the terminal sends run_command (tools) and reads a text answer at once (":batch"
     * variants answer later, through OpenRouter's batch processing).
     */
    public function suitsTheTerminal(): bool
    {
        return $this->supports('tools') && \in_array('text', $this->outputModalities, true) && !str_ends_with($this->id, ':batch');
    }
}
