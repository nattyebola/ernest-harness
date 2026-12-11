<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tool definitions in the turn's language: a tool's description and its parameters' descriptions are keys of the
 * `prompts` domain (`#[AsTool(description: 'tool.….description')]`, `@param string $x tool.….x`), translated at each
 * getTools() since the locale changes from one turn to the next (LocaleSwitcher::runWithLocale). Every toolbox of
 * every agent goes through it, so a new tool only needs its keys in translations/prompts+intl-icu.*.xlf.
 */
#[AsTagDecorator('ai.toolbox')]
final readonly class TranslatedToolbox implements ToolboxInterface
{
    public function __construct(
        #[AutowireDecorated]
        private ToolboxInterface $inner,
        private TranslatorInterface $translator,
    ) {
    }

    public function getTools(): array
    {
        return array_map($this->translated(...), $this->inner->getTools());
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->inner->execute($toolCall);
    }

    private function translated(Tool $tool): Tool
    {
        $parameters = $tool->getParameters();
        if (null !== $parameters) {
            foreach ($parameters['properties'] as $name => $property) {
                // symfony/ai describes a parameter only when its @param says something (MethodDescriber), whatever its
                // JsonSchema type claims
                if (isset($property['description'])) { // @phpstan-ignore isset.offset
                    $parameters['properties'][$name]['description'] = $this->translator->trans($property['description'], domain: 'prompts');
                }
            }
        }

        return new Tool(
            $tool->getReference(),
            $tool->getName(),
            $this->translator->trans($tool->getDescription(), domain: 'prompts'),
            $parameters,
            $tool->getMetadata(),
            $tool->getEffectHints(),
        );
    }
}
