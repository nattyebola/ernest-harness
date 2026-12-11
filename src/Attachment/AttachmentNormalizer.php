<?php

declare(strict_types=1);

namespace App\Attachment;

use Symfony\AI\Platform\Contract;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * An attachment as OpenRouter's chat completions read it: a photo as an "image_url" block, a PDF as a "file" block
 * (its name and its bytes as a data URL), both inline. The latest one carries the call's "cache_control" when the
 * call asks for the cache (PromptCacheInputProcessor): the next turns read the conversation back from the cache up to
 * it, the photo or PDF included (the request's own point, at its end, is never found again from one turn to the
 * next).
 *
 * Wired into the OpenRouter platform's contract by OpenRouterContractPass (debt M2); kept out of the application's
 * serializer.
 */
#[Exclude]
final class AttachmentNormalizer implements NormalizerInterface
{
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AttachmentContent;
    }

    public function getSupportedTypes(?string $format): array
    {
        // Not cacheable: the answer depends on the call's options.
        return [AttachmentContent::class => false];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        \assert($data instanceof AttachmentContent);

        $block = Attachment::IMAGE === $data->attachment->kind()
            ? ['type' => 'image_url', 'image_url' => ['url' => $data->dataUrl()]]
            : ['type' => 'file', 'file' => ['filename' => $data->fileName(), 'file_data' => $data->dataUrl()]];

        $options = $context[Contract::CONTEXT_OPTIONS] ?? [];
        if ($data->cachePoint && \is_array($options) && isset($options['cache_control'])) {
            $block['cache_control'] = $options['cache_control'];
        }

        return $block;
    }
}
