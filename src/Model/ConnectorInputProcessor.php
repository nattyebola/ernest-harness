<?php

declare(strict_types=1);

namespace App\Model;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

/**
 * Both agents (open_router, ollama) serve every connector of their type: the call goes to the model of the current
 * connector (ModelSelection), and for OpenRouter, pinned to its providers. Pinned, without fallback: the answer must
 * not silently come from another provider, whose quantization or price differ (OpenRouter "provider" routing option,
 * passed as is in the request body).
 */
#[AsInputProcessor(agent: 'ai.agent.open_router', priority: 20)]
#[AsInputProcessor(agent: 'ai.agent.ollama', priority: 20)]
final readonly class ConnectorInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private ModelSelection $selection,
    ) {
    }

    public function processInput(Input $input): void
    {
        $input->setModel($this->selection->model() ?? throw new \LogicException('No model for this call: its connector was not chosen (ModelChoice) or left the catalog.'));
        $providers = $this->selection->providers();
        if ([] !== $providers) {
            $input->setOptions([...$input->getOptions(), 'provider' => ['order' => $providers, 'allow_fallbacks' => false]]);
        }
    }
}
