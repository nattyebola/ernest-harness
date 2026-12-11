<?php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\ConversationBusyException;
use App\Chat\ConversationDeleter;
use App\Chat\ConversationTopic;
use App\Entity\Conversation;
use App\Entity\User;
use App\Security\ConversationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/conversations')]
final class ConversationController extends AbstractController
{
    #[Route('/{id}', name: 'chat_show', methods: ['GET'])]
    #[IsGranted(ConversationVoter::ACCESS, 'conversation')]
    public function show(Conversation $conversation, Request $request, Authorization $mercure): Response
    {
        // The subscription cookie, shared by every tab, grants all the owner's conversations: opening
        // another conversation in a second tab keeps the first one live. turbo_stream_from() adds this page's topic.
        $mercure->setCookie($request, ['urlpattern' => [ConversationTopic::ownedBy($conversation->getOwner())]]);

        // The thread, the running turns, the form, the gauge and the files are Live Components
        // (ConversationView, Turn, ContextButton, FilesButton, FileManager): they render from the database themselves.
        return $this->render('chat/show.html.twig', [
            'conversation' => $conversation,
            'topic' => ConversationTopic::of($conversation),
        ]);
    }

    #[Route('/{id}/delete', name: 'chat_delete', methods: ['POST'])]
    #[IsGranted(ConversationVoter::DELETE, 'conversation')]
    #[IsCsrfTokenValid('delete-conversation')]
    public function delete(#[CurrentUser] User $user, Conversation $conversation, ConversationDeleter $deleter): RedirectResponse
    {
        $owner = $conversation->getOwner();
        // An admin deleting someone else's conversation goes back to that account's list.
        $back = $owner->getId() === $user->getId()
            ? $this->generateUrl('app_home')
            : $this->generateUrl('admin_user_conversations', ['id' => $owner->getId()]);

        try {
            $deleter->delete($conversation);
            $this->addFlash('success', 'conversation.deleted');
        } catch (ConversationBusyException) {
            $this->addFlash('warning', 'conversation.busy');
        }

        return $this->redirect($back);
    }
}
