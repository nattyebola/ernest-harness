<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;

/**
 * Compaction step 1/2, before every other processor (priority 10).
 *
 * At this point the MessageBag is still the conversation object the agent will save:
 * the summary written into its metadata is therefore persisted with it. The messages are left untouched.
 */
// No target agent: applies to every agent in ai.yaml, hence to any model added to the catalog.
#[AsInputProcessor(priority: 10)]
final readonly class CompactionInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private ConversationCompactor $compactor,
        private MessageStoreInterface $store,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $knownModel = $bag->getMetadata()->get(ConversationCompactor::MODEL_KEY);
        $compacted = $this->compactor->compactIfNeeded($bag, $input->getModel());

        // Saved right away rather than after the first round of tools: the live gauge, reread from the store
        // before each model call, sees the summary and the right window from the first call. Bonus: a summary
        // (a costly model call) survives a turn that fails afterwards.
        if ($compacted || $knownModel !== $input->getModel()) {
            $this->store->save($bag);
        }
    }
}
