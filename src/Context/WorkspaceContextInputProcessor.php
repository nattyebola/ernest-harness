<?php

declare(strict_types=1);

namespace App\Context;

use App\Workspace\Workspace;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Context injection: the conversation's work directory (conversations/{uuid}/), deleted along with it.
 *
 * Same place as the clock (last user message, sent copy only) rather than the system prompt:
 * the path changes from one conversation to the next and would break the prefix cache. Runs right after the clock.
 */
#[AsInputProcessor(priority: -61)]
final readonly class WorkspaceContextInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private Workspace $workspace,
        private TranslatorInterface $translator,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $last = array_find(array_reverse($bag->getMessages()), fn ($message): bool => $message instanceof UserMessage);
        $directory = $this->workspace->workDirectory();
        if (null === $last || null === $directory) {
            return;
        }

        $context = new Text("\n".$this->translator->trans('context.workdir', ['path' => $directory], 'prompts'));
        $input->setMessageBag($bag->replace($last->getId(), Message::ofUser(...[...$last->getContent(), $context])));
    }
}
