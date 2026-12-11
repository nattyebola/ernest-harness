<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Chat\MessageSender;
use App\Entity\Conversation;
use App\Entity\User;
use App\Form\MessageType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Voice\AccountTranscription;
use App\Voice\TranscriptionAction;
use App\Workspace\FileRefused;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * A conversation not created yet: model choice and first message (home page). Nothing is stored until the
 * first send, which creates the conversation and goes to its page: no empty conversation in the list.
 *
 * Usage: <twig:NewConversation />
 */
#[AsLiveComponent]
final class NewConversation extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    /** Set by send() when the account's turn budget is spent (this render only). */
    public bool $rateLimited = false;

    /** Set by send() when a sharing limit refuses the turn (TurnFailure kind, this render only). */
    public ?string $limitReached = null;

    /** @var list<FileRefused> Attachments refused by the last send, which then sent nothing (this render only). */
    public array $refused = [];

    public function __construct(
        private readonly ModelAvailability $availability,
        private readonly ModelCatalog $catalog,
        private readonly MessageSender $sender,
        private readonly AccountTranscription $transcription,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The composer's microphone (chat/_microphone.html.twig): null without it; else whether the transcribed question
     * is sent right away. Its cost is priced at the model chosen in the form (no conversation yet).
     *
     * @return array{send: bool, conversation: null}|null
     */
    public function getMicrophone(): ?array
    {
        $user = $this->user();

        return $this->transcription->allows($user) ? ['send' => TranscriptionAction::Send === $user->getTranscriptionAction(), 'conversation' => null] : null;
    }

    /**
     * Creates the conversation with its first turn, then opens it. Nothing is created when the form is invalid,
     * the budget spent or an attachment refused: the text stays in the form.
     */
    #[LiveAction]
    public function send(Request $request): ?Response
    {
        $this->submitForm();

        $user = $this->user();
        /** @var array{text: string, connector: string, transcriptions?: ?string} $data */
        $data = $this->getForm()->getData();
        // Before the rate limit: a refused turn must not use up the account's budget of turns.
        $this->limitReached = $this->sender->limitFor($user, $data['connector']);
        if (null !== $this->limitReached) {
            $this->logger->info('Chat turn refused by a sharing limit.', ['user' => $user->getId(), 'limit' => $this->limitReached]);

            return null;
        }
        if (!$this->sender->withinBudget($user)) {
            $this->logger->info('Chat turn refused by the rate limiter.', ['user' => $user->getId()]);
            $this->rateLimited = true;

            return null;
        }

        // Checked before anything exists: a refused file must not leave a conversation behind.
        [$attachments, $this->refused] = $this->sender->checkAttachments($request->files->all(MessageSender::ATTACHMENTS));
        if ([] !== $this->refused) {
            return null;
        }

        // Titled by the text alone, without the attachment lines.
        $conversation = new Conversation(Uuid::v7(), $user, $data['text'], $data['connector']);
        try {
            $this->sender->send($conversation, $data['text'], $attachments, MessageSender::transcriptionIds($data['transcriptions'] ?? null));
        } catch (FileRefused $refused) {
            $this->refused[] = $refused;

            return null;
        }

        // #latest, like the conversation links: Turbo opens the page at the end of the thread, where the turn is
        // written; at its top, what arrives below would slide under the docked composer.
        return $this->redirectToRoute('chat_show', ['id' => $conversation->getId(), '_fragment' => 'latest']);
    }

    /**
     * @return FormInterface<array{text: string, connector?: string, transcriptions?: ?string}|null>
     */
    protected function instantiateForm(): FormInterface
    {
        $models = $this->availability->availableFor($this->user());
        $default = $this->catalog->defaultName();

        // The harness's default model comes first in the choice when the account may use it, otherwise the first
        // available one.
        $data = null !== $default && \in_array($default, $models, true) ? ['text' => '', 'connector' => $default] : null;

        // PHPStan types the form from each case of $data: with an array it infers FormInterface<array>, which the
        // FormInterface<array|null> declared above does not accept (TData is not covariant).
        /** @var FormInterface<array{text: string, connector?: string, transcriptions?: ?string}|null> $form */
        $form = $this->createForm(MessageType::class, $data, [
            'with_connector' => true,
            // Only the models available to the user: ChoiceType rejects any other value sent by hand.
            'models' => $models,
            // Submitted through a LiveAction, which Live Components protect themselves (see ConversationView).
            'csrf_protection' => false,
        ]);

        return $form;
    }

    /**
     * Fields are sent with the action only: no re-render on each change of the text area.
     */
    private function getDataModelValue(): string
    {
        return 'norender|*';
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $user;
    }
}
