<?php

declare(strict_types=1);

namespace App\SystemPrompt;

use App\Model\ModelSelection;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Puts an overridden system prompt, or the default followed by the additional instructions (SystemPrompts::override()),
 * in the sent copy, just before symfony/ai's own
 * processor (priority −30), which adds the translated default only when the bag has no system message yet. Without
 * either, it does nothing: the default stays symfony/ai's (its processor is not replaced).
 *
 * The stored history never holds a system message (the agent saves the conversation before the processors run), so
 * each call starts without one. After the compaction step 1 (priority 10), before the summary is added to the system
 * message (−50).
 */
// No target agent: applies to every agent in ai.yaml.
#[AsInputProcessor(priority: -20)]
final readonly class SystemPromptOverrideInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private SystemPrompts $prompts,
        private ModelSelection $selection,
        // Its locale is the turn's: TurnRunner wraps the call in LocaleSwitcher::runWithLocale().
        private TranslatorInterface $translator,
    ) {
    }

    public function processInput(Input $input): void
    {
        $text = $this->prompts->override($this->selection->connector(), $this->translator->getLocale());
        if (null === $text) {
            return;
        }

        $input->setMessageBag($input->getMessageBag()->withSystemMessage(Message::forSystem($text)));
    }
}
