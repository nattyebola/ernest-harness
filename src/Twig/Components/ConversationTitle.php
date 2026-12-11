<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Conversation;
use App\Form\ConversationTitleType;
use App\Security\ConversationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The conversation's title in its header (chat/_model.html.twig), renamed in place by its owner: a pencil opens a
 * field, Enter or "Save" renames, the left panel follows (ConversationList::RENAMED).
 *
 * Usage: <twig:ConversationTitle id="conversation-title" :conversationId="conversation.id.toRfc4122" />
 * A child of ConversationView: its re-renders (end of each turn) skip it, a field being edited stays open.
 */
#[AsLiveComponent]
final class ConversationTitle extends AbstractController
{
    use ComponentToolsTrait;
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public string $conversationId = '';

    #[LiveProp]
    public bool $editing = false;

    private ?Conversation $conversation = null;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[PostHydrate]
    public function checkAccess(): void
    {
        $this->conversation();
    }

    #[LiveAction]
    public function edit(): void
    {
        $this->editing = true;
        // The current title, even if it changed in another tab since the page was loaded.
        $this->resetForm();
    }

    #[LiveAction]
    public function cancel(): void
    {
        $this->editing = false;
        $this->resetForm();
        $this->isValidated = false;
        $this->validatedFields = [];
    }

    /**
     * Invalid (blank, too long): re-rendered with the error, the field stays open.
     */
    #[LiveAction]
    public function rename(): void
    {
        $this->submitForm();

        /** @var array{title: string} $data */
        $data = $this->getForm()->getData();
        $this->conversation()->rename($data['title']);
        $this->entityManager->flush();
        $this->emit(ConversationList::RENAMED);
        $this->cancel();
    }

    public function getConversation(): Conversation
    {
        return $this->conversation();
    }

    /**
     * @return FormInterface<array{title: string}>
     */
    protected function instantiateForm(): FormInterface
    {
        // Live Components protect their actions themselves (POST with a custom Accept header).
        return $this->createForm(ConversationTitleType::class, ['title' => $this->conversation()->getTitle()], ['csrf_protection' => false]);
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= $this->access->get($this->conversationId);
    }
}
