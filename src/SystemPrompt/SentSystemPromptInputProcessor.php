<?php

declare(strict_types=1);

namespace App\SystemPrompt;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

/**
 * Notes the system prompt each call sends, once it is chosen: after the override (−20) and symfony/ai's default (−30),
 * before the compaction summary is added to it (−50) and the injected context (−60 and below).
 */
// No target agent: applies to every agent in ai.yaml.
#[AsInputProcessor(priority: -40)]
final readonly class SentSystemPromptInputProcessor implements InputProcessorInterface
{
    public function __construct(private SentSystemPrompt $sent)
    {
    }

    public function processInput(Input $input): void
    {
        $content = $input->getMessageBag()->getSystemMessage()?->getContent();
        if (\is_string($content)) {
            $this->sent->sent($content);
        }
    }
}
