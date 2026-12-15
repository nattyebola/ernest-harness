<?php

declare(strict_types=1);

namespace App\Context;

use App\Workspace\Library;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Context injection: which reference documents the model can read (App\Workspace\Library), nothing when there is none.
 *
 * Same place as the clock (last user message, sent copy only) rather than the system prompt: an admin who writes their
 * own prompt keeps it, and adding a document does not break the prefix cache. Runs before the clock, so that the
 * terminal's instructions stay the last thing read.
 */
#[AsInputProcessor(priority: -59)]
final readonly class LibraryContextInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private Library $library,
        private TranslatorInterface $translator,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $last = array_find(array_reverse($bag->getMessages()), fn ($message): bool => $message instanceof UserMessage);
        $documents = null === $last ? [] : $this->library->outline();
        if (null === $last || [] === $documents) {
            return;
        }

        $context = new Text("\n\n".$this->translator->trans('context.library', ['documents' => implode("\n", $documents)], 'prompts'));
        $input->setMessageBag($bag->replace($last->getId(), Message::ofUser(...[...$last->getContent(), $context])));
    }
}
