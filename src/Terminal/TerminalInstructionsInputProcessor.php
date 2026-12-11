<?php

declare(strict_types=1);

namespace App\Terminal;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells the model how to type commands (context.terminal). Same place as the other injected context (last user
 * message, sent copy only, after the work directory).
 */
#[AsInputProcessor(priority: -62)]
final readonly class TerminalInstructionsInputProcessor implements InputProcessorInterface
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $last = array_find(array_reverse($bag->getMessages()), static fn ($message): bool => $message instanceof UserMessage);
        if (null === $last) {
            return;
        }

        $context = new Text("\n".$this->translator->trans('context.terminal', [], 'prompts'));
        $input->setMessageBag($bag->replace($last->getId(), Message::ofUser(...[...$last->getContent(), $context])));
    }
}
