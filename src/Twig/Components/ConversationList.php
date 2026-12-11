<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\ConversationHit;
use App\Chat\ConversationSearch;
use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ConversationRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Left panel of the conversation pages: the signed-in user's conversations, latest first, the open one marked; or,
 * while something is typed in its search field, the conversations where it is found (ConversationSearch).
 *
 * Usage: <twig:ConversationList id="conversation-list" :currentId="conversation.id.toRfc4122" />
 * (an explicit id: the worker's end-of-turn signal targets it, the order follows the last answer).
 * Always the signed-in user's own list: no owner prop for the browser to change.
 */
#[AsLiveComponent]
final class ConversationList
{
    use DefaultActionTrait;

    /** Emitted by ConversationTitle after a rename: the list shows the new title. */
    public const string RENAMED = 'conversation:renamed';

    /** The conversation open on the page, if any (NewConversation: none). */
    #[LiveProp]
    public ?string $currentId = null;

    /** What the user looks for; blank: the list of conversations. Cut by ConversationSearch, never trusted as HTML. */
    #[LiveProp(writable: true)]
    public string $query = '';

    /** @var list<ConversationHit>|null this render's results */
    private ?array $hits = null;

    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ConversationSearch $search,
        private readonly Security $security,
    ) {
    }

    /**
     * Listening re-renders the list, which reads the titles again.
     */
    #[LiveListener(self::RENAMED)]
    public function refresh(): void
    {
        // Nothing to do: being called is what re-renders the list (getConversations() reads the titles again).
    }

    /**
     * Escape in the search field: back to the list (and not the page's Escape → Stop shortcut).
     */
    #[LiveAction]
    public function clear(): void
    {
        $this->query = '';
    }

    public function isSearching(): bool
    {
        return '' !== trim($this->query);
    }

    /**
     * @return list<Conversation>
     */
    public function getConversations(): array
    {
        return $this->conversations->findLatestOf($this->user());
    }

    /**
     * @return list<ConversationHit>
     */
    public function getHits(): array
    {
        return $this->hits ??= $this->search->of($this->user(), $this->query);
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $user;
    }
}
