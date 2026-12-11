<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use App\Entity\User;

/**
 * A conversation's private Mercure topic, filed under its owner's account.
 *
 * The page subscribes to its own conversation's topic only, but the subscription cookie grants the owner's whole
 * pattern (ownedBy(), a Mercure 1.0 "urlpattern" grant): the cookie is shared by every tab of the browser, so a tab
 * opened on another conversation never takes the first one's access away. The cookie keeps
 * the same size whatever the number of conversations, and a tab receives nothing but its own conversation's signals.
 *
 * URLs rather than URNs: Mercure matches URL patterns on URLs. The host is a name, never resolved.
 */
final class ConversationTopic
{
    private const string BASE = 'https://harness.local/users/';

    public static function of(Conversation $conversation): string
    {
        return self::BASE.self::ownerId($conversation->getOwner()).'/conversations/'.$conversation->getId()->toRfc4122();
    }

    /**
     * The topics of all the conversations of this account, as a URL pattern ("1/…" never matches "10/…").
     */
    public static function ownedBy(User $owner): string
    {
        return self::BASE.self::ownerId($owner).'/conversations/*';
    }

    private static function ownerId(User $owner): int
    {
        return $owner->getId() ?? throw new \LogicException('An account without an id has no Mercure topic.');
    }
}
