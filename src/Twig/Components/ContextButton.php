<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\Usage;
use App\Context\ContextStatus;
use App\Context\ConversationCompactor;
use App\Entity\Conversation;
use App\OpenRouter\OpenRouterBilling;
use App\Repository\ModelCallRepository;
use App\Security\ConversationAccess;
use App\Sharing\ShareStatus;
use App\Sharing\Sharing;
use App\Sharing\TokenPrice;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The composer's "Context" button: a
 * ring filled as the conversation's context is, and its percentage; a click opens a panel above it (a Bootstrap
 * dropup) with the context gauge, what the conversation cost (paid calls only) and the owner's share of the month.
 *
 * Usage: <twig:ContextButton id="context-status" :conversationId="conversation.id.toRfc4122" />
 * Re-rendered when the worker signals it (live_render): right before each model call, at the end of a turn, and when
 * a cost changes outside a turn (LivePublisher::costChanged()). Bootstrap's open state survives it: Live keeps the
 * classes and attributes another script changed.
 */
#[AsLiveComponent]
final class ContextButton
{
    use DefaultActionTrait;

    /** Signed by Live Components: the browser cannot point the button at another conversation. */
    #[LiveProp]
    public string $conversationId = '';

    private ?Conversation $conversation = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ConversationCompactor $compactor,
        private readonly MessageStoreInterface $store,
        private readonly ModelCallRepository $modelCalls,
        private readonly OpenRouterBilling $billing,
        private readonly Sharing $sharing,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    public function getStatus(): ContextStatus
    {
        return $this->compactor->status($this->store->load($this->conversation()->getId()));
    }

    /**
     * What the conversation's model calls cost so far (model_call: agent rounds and compaction summaries, OpenRouter
     * only); null without a paid call (a local model only).
     */
    public function getUsage(): ?Usage
    {
        $total = $this->modelCalls->totalOf($this->conversation()->getId());
        if (0 === $total['calls']) {
            return null;
        }

        return new Usage($total['calls'], $total['prompt'], $total['completion'], $total['cached'], $total['cost'], $this->billing->real($total['cost']));
    }

    /**
     * The owner's share of the common token envelope this month; null for an account without paid models.
     */
    public function getShare(): ?ShareStatus
    {
        return $this->sharing->statusOf($this->conversation()->getOwner());
    }

    /**
     * The share's dollar equivalent (an estimate); null when no price is known.
     */
    public function getPrice(): ?TokenPrice
    {
        return $this->sharing->tokenPrice();
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
