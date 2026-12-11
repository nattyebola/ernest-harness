<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Conversation;
use App\Repository\ConversationRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The conversation of a Live Component, loaded from its (signed) id prop and checked on every Live request:
 * each re-render or action is a new HTTP request, it gets the same check as the routes (ConversationVoter).
 */
final readonly class ConversationAccess
{
    public function __construct(
        private ConversationRepository $conversations,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function get(string $conversationId): Conversation
    {
        $conversation = $this->conversations->find($conversationId) ?? throw new NotFoundHttpException();
        if (!$this->authorization->isGranted(ConversationVoter::ACCESS, $conversation)) {
            throw new AccessDeniedException();
        }

        return $conversation;
    }
}
