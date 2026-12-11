<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Conversation;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * ACCESS: reading and sending, reserved to the owner.
 * DELETE: the owner, or an administrator (who sees the list of titles, never the content).
 *
 * @extends Voter<string, Conversation>
 */
final class ConversationVoter extends Voter
{
    public const string ACCESS = 'CONVERSATION_ACCESS';
    public const string DELETE = 'CONVERSATION_DELETE';

    public function __construct(private readonly AccessDecisionManagerInterface $decisions)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::ACCESS, self::DELETE], true) && $subject instanceof Conversation;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $owner = $subject->getOwner()->getId() === $user->getId();

        return self::DELETE === $attribute ? $owner || $this->decisions->decide($token, ['ROLE_ADMIN']) : $owner;
    }
}
