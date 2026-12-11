<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

/**
 * Harness guard: caps the length of a local model answer (<think> reasoning included).
 *
 * Without a limit, a model stuck in a loop blocks the worker indefinitely (qwen3:14b: 38,000 tokens in 14 min,
 * conversation frozen on the front end). 4096 tokens ≈ 90 s at worst on the local GPU.
 *
 * Not in ai.yaml ("model?num_predict=…"): symfony/ai's Ollama catalog sends the raw name to /api/show,
 * which rejects it. Restricted to the Ollama agent: OpenRouter does not know num_predict. The Ollama client puts this key in the "options" of /api/chat; it applies to
 * every call of the tool loop.
 */
#[AsInputProcessor(agent: 'ai.agent.ollama')]
final readonly class OllamaGenerationLimitInputProcessor implements InputProcessorInterface
{
    public const int MAX_TOKENS = 4096;

    public function processInput(Input $input): void
    {
        // "+=": an explicit limit from the caller takes precedence.
        $input->setOptions($input->getOptions() + ['num_predict' => self::MAX_TOKENS]);
    }
}
