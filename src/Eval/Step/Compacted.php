<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Context\ConversationCompactor;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Action: summarises the conversation now, like /compact in agent:chat (everything before the last two turns, by the
 * conversation's own model, in its language), whatever the context's size. To replay successive compactions.
 */
#[AsTaggedItem('compacted')]
final readonly class Compacted implements EvalStep
{
    public function __construct(
        private ConversationCompactor $compactor,
        private MessageStoreInterface $store,
        private ModelCatalog $catalog,
        private ModelSelection $selection,
        private LocaleSwitcher $localeSwitcher,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $conversation = $this->store->load($trial->conversationId);
        // The trial's model: another OpenRouter model than the connector's when the series evaluates one.
        $model = $this->selection->model() ?? $this->catalog->modelOf($trial->connector);
        if (!$this->localeSwitcher->runWithLocale($trial->locale, fn (): bool => $this->compactor->compact($conversation, $model))) {
            // The file is wrong (too few turns before it), not the model.
            throw new \LogicException('Nothing to summarise: at least three questions must come before this step.');
        }
        // Same messages, metadata enriched with the summary: accepted by the append-only store.
        $this->store->save($conversation);

        return null;
    }
}
