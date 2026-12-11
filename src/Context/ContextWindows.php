<?php

declare(strict_types=1);

namespace App\Context;

use App\Model\ConnectorType;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use App\OpenRouter\OpenRouterModelList;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A model's context window size (in tokens): app.context_windows first (an explicit cap wins), then, for an OpenRouter
 * model, the window OpenRouter gives for the selected providers, then the default.
 */
final readonly class ContextWindows
{
    private const int FALLBACK = 16384;

    // Share of the model's window a single tool output may take (~2,400 tokens for qwen3's 16k).
    // Real cases: a 44 KB grep (≈ 12,000 tokens), then a 500-line read_file of a log (50 KB),
    // each filled the window on its own; the last round of tool results is never evicted.
    private const float TOOL_OUTPUT_SHARE = 0.15;

    /**
     * @param array<string, int> $windows
     */
    public function __construct(
        #[Autowire(param: 'app.context_windows')]
        private array $windows,
        private ModelSelection $selection,
        private ModelCatalog $catalog,
        // Null in the unit tests of classes that use no OpenRouter model.
        private ?OpenRouterModelList $openRouter = null,
        // Null in the unit tests: the default ratio.
        private ?TokenCalibration $calibration = null,
    ) {
    }

    public function of(?string $model): int
    {
        return (null !== $model ? $this->windows[$model] ?? $this->openRouterWindow($model) : null) ?? $this->windows['default'] ?? self::FALLBACK;
    }

    /**
     * Window of the current call's model (ModelSelection); outside a call, the default value.
     */
    public function ofCurrentModel(): int
    {
        return $this->of($this->selection->model());
    }

    /**
     * Maximum size, in characters, of one tool output for the current conversation's model.
     */
    public function toolOutputBudget(): int
    {
        $model = $this->selection->model();

        return (int) ($this->of($model) * self::TOOL_OUTPUT_SHARE * ($this->calibration?->charsPerToken($model) ?? TokenEstimator::CHARS_PER_TOKEN));
    }

    private function openRouterWindow(string $model): ?int
    {
        $current = $this->selection->model() === $model;
        $name = $this->selection->connectorFor($model);
        // A local model never asks OpenRouter.
        if (!$this->openRouter instanceof OpenRouterModelList || (null !== $name && ConnectorType::OpenRouter !== $this->catalog->typeOf($name))) {
            return null;
        }

        return $this->openRouter->contextWindow($model, match (true) {
            $current => $this->selection->providers(),
            null !== $name => $this->catalog->providersOf($name),
            default => [],
        });
    }
}
