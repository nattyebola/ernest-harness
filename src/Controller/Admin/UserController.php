<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Chat\ConversationBusyException;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Repository\UserRepository;
use App\User\UserDeletionRefusedException;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/users')]
#[IsGranted('ROLE_ADMIN')]
final class UserController extends AbstractController
{
    #[Route('', name: 'admin_user_index', methods: ['GET'])]
    public function index(UserRepository $users): Response
    {
        return $this->render('admin/user/index.html.twig', ['users' => $users->findBy([], ['email' => 'ASC'])]);
    }

    /**
     * The form is a Live Component (UserForm): it validates and saves itself.
     */
    #[Route('/new', name: 'admin_user_new', methods: ['GET'])]
    public function new(): Response
    {
        return $this->render('admin/user/form.html.twig', ['user' => new User()]);
    }

    #[Route('/{id}/edit', name: 'admin_user_edit', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function edit(User $user): Response
    {
        return $this->render('admin/user/form.html.twig', ['user' => $user]);
    }

    #[Route('/{id}/conversations', name: 'admin_user_conversations', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function conversations(User $user, ConversationRepository $conversations): Response
    {
        // Titles and dates only: the content stays reserved to the owner (ConversationVoter::ACCESS).
        return $this->render('admin/user/conversations.html.twig', ['user' => $user, 'conversations' => $conversations->findLatestOf($user, 500)]);
    }

    #[Route('/{id}/delete', name: 'admin_user_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('delete-user')]
    public function delete(User $user, #[CurrentUser] User $admin, UserManager $users): RedirectResponse
    {
        try {
            $users->delete($user, $admin);
            $this->addFlash('success', 'admin.user.deleted');
        } catch (UserDeletionRefusedException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (ConversationBusyException) {
            $this->addFlash('warning', 'conversation.busy');
        }

        return $this->redirectToRoute('admin_user_index');
    }
}
