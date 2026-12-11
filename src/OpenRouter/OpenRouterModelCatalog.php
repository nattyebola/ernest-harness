<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Model\ConnectorType;
use App\OpenRouter\Transcription\TranscriptionModel;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\OpenRouter\SpeechModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\InMemoryModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Model catalogue of the "openrouter" platform (ai.yaml model_catalog.service): every model OpenRouter lists today
 * (OpenRouterModelList), instead of the bridge's bundled list.
 *
 * Replaces the bridge's own API catalogue, which throws on the first unknown modality:
 * here an unknown modality is ignored, the model stays usable for what we know of it.
 *
 * Voice models are not in that list (GET /api/v1/models leaves them out): one of OpenRouter's speech list
 * (OpenRouterVoiceModels) is the bridge's SpeechModel, which its Speech\ModelClient sends to /api/v1/audio/speech; one
 * of its transcription list is a TranscriptionModel, which OpenRouterPlatform sends to /api/v1/audio/transcriptions.
 */
final readonly class OpenRouterModelCatalog implements ModelCatalogInterface
{
    private const array INPUTS = [
        'text' => Capability::INPUT_TEXT,
        'image' => Capability::INPUT_IMAGE,
        'audio' => Capability::INPUT_AUDIO,
        'file' => Capability::INPUT_PDF,
        'video' => Capability::INPUT_VIDEO,
    ];

    private const array OUTPUTS = [
        'text' => Capability::OUTPUT_TEXT,
        'image' => Capability::OUTPUT_IMAGE,
        'audio' => Capability::OUTPUT_AUDIO,
    ];

    public function __construct(
        private OpenRouterModelList $list,
        private OpenRouterVoiceModels $voices,
    ) {
    }

    public function getModel(string $modelName): Model
    {
        // Same lookup as the bridge: options after "?", then the base model of a variant ("…:free", "…:nitro").
        $name = explode('?', $modelName, 2)[0];
        $model = $this->list->find($name) ?? (str_contains($name, ':') ? $this->list->find(explode(':', $name, 2)[0]) : null);
        if (!$model instanceof OpenRouterModel) {
            return $this->voiceModel($name) ?? throw new ModelNotFoundException(\sprintf('Model "%s" not in the OpenRouter catalogue.', $name));
        }

        // The in-memory catalogue parses the options and the variant, as the bridge does.
        return new InMemoryModelCatalog([$model->id => $this->definition($model)])->getModel($modelName);
    }

    public function getModels(): array
    {
        return array_map($this->definition(...), $this->list->all());
    }

    private function voiceModel(string $name): SpeechModel|TranscriptionModel|null
    {
        if ('' === $name) {
            return null;
        }
        try {
            if ($this->voices->find(ConnectorType::Speech, $name) instanceof VoiceModel) {
                return new SpeechModel($name, [Capability::INPUT_TEXT, Capability::OUTPUT_AUDIO, Capability::TEXT_TO_SPEECH]);
            }
            if ($this->voices->find(ConnectorType::Transcription, $name) instanceof VoiceModel) {
                return new TranscriptionModel($name, [Capability::INPUT_AUDIO, Capability::OUTPUT_TEXT, Capability::SPEECH_TO_TEXT]);
            }
        } catch (ExceptionInterface) {
            return null;
        }

        return null;
    }

    /**
     * @return array{class: class-string<Model>, capabilities: list<Capability>}
     */
    private function definition(OpenRouterModel $model): array
    {
        $capabilities = [Capability::INPUT_MESSAGES, Capability::OUTPUT_STREAMING];
        foreach ($model->inputModalities as $modality) {
            if (isset(self::INPUTS[$modality])) {
                $capabilities[] = self::INPUTS[$modality];
            }
        }
        foreach ($model->outputModalities as $modality) {
            if (isset(self::OUTPUTS[$modality])) {
                $capabilities[] = self::OUTPUTS[$modality];
            }
        }
        if ($model->supports('structured_outputs')) {
            $capabilities[] = Capability::OUTPUT_STRUCTURED;
        }
        // "tools", not "tool_choice" (the bridge's test): the terminal sends run_command, tool_choice is never set.
        if ($model->supports('tools')) {
            $capabilities[] = Capability::TOOL_CALLING;
        }

        return ['class' => CompletionsModel::class, 'capabilities' => $capabilities];
    }
}
