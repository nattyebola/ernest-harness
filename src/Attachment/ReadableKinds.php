<?php

declare(strict_types=1);

namespace App\Attachment;

use App\Model\ConnectorType;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use App\OpenRouter\OpenRouterModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;

/**
 * The kinds of attachment (Attachment::IMAGE, Attachment::PDF) a model reads as such, from its input modalities in
 * OpenRouter's catalogue. None for a local model (only named), nor for a model the
 * catalogue does not know or cannot be reached for.
 */
final readonly class ReadableKinds
{
    public function __construct(
        private OpenRouterModelCatalog $openRouter,
        private ModelCatalog $catalog,
        private ModelSelection $selection,
    ) {
    }

    /**
     * @return list<string>
     */
    public function ofModel(string $model): array
    {
        if ('' === $model) {
            return [];
        }
        try {
            $definition = $this->openRouter->getModel($model);
        } catch (ExceptionInterface|HttpException) {
            return [];
        }

        return array_values(array_filter([
            $definition->supports(Capability::INPUT_IMAGE) ? Attachment::IMAGE : null,
            $definition->supports(Capability::INPUT_PDF) ? Attachment::PDF : null,
        ]));
    }

    /**
     * @return list<string>
     */
    public function ofConnector(?string $connector): array
    {
        if (null === $connector || !$this->catalog->has($connector) || ConnectorType::OpenRouter !== $this->catalog->typeOf($connector)) {
            return [];
        }

        return $this->ofModel($this->catalog->modelOf($connector));
    }

    /**
     * What a model reads when called through its connector (ModelSelection::connectorFor()): none through a local
     * connector, as AttachmentsInputProcessor only runs for OpenRouter's agent; a model no connector serves is asked to
     * OpenRouter's catalogue.
     *
     * @return list<string>
     */
    public function ofCalledModel(?string $model): array
    {
        if (null === $model || '' === $model) {
            return [];
        }
        $connector = $this->selection->connectorFor($model);
        if (null !== $connector && (!$this->catalog->has($connector) || ConnectorType::OpenRouter !== $this->catalog->typeOf($connector))) {
            return [];
        }

        return $this->ofModel($model);
    }
}
