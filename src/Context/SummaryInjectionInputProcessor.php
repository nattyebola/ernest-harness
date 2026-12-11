<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compaction step 2/2, after the system prompt is added (priority -50 < -30).
 *
 * Builds what the model actually receives: system prompt + summary (and the copied last answer),
 * then the uncovered messages.
 * Works on a copy: the full history stays intact in the store.
 */
// No target agent: applies to every agent in ai.yaml, hence to any model added to the catalog.
#[AsInputProcessor(priority: -50)]
final readonly class SummaryInjectionInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private ConversationCompactor $compactor,
        private TranslatorInterface $translator,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $summary = $this->compactor->summary($bag);
        if (null === $summary) {
            return;
        }

        $lastAnswer = $this->compactor->lastAnswer($bag);
        $systemPrompt = $bag->getSystemMessage()?->getContent();
        $system = (\is_string($systemPrompt) ? $systemPrompt."\n\n" : '')
            .$this->translator->trans('context.summary', [
                'summary' => $summary,
                // ICU cannot test for an empty string: explicit selector, as for summary.request.
                'has_last' => null === $lastAnswer ? 'no' : 'yes',
                'last_answer' => $lastAnswer ?? '',
            ], 'prompts');

        $sent = MessageBag::forId($bag->getId(), Message::forSystem($system), ...$this->compactor->pendingMessages($bag));
        // The metadata (language, timezone…) is carried over: later processors need it.
        $sent->getMetadata()->set($bag->getMetadata()->all());
        $input->setMessageBag($sent);
    }
}
