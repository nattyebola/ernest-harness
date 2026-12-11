<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Chat\LivePublisher;
use App\Image\BankImages;
use App\Message\BankImagesRequested;
use App\Repository\ConversationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Looks up again the photos a turn could not get (BankImagesRequested) and, when some were settled, refreshes the
 * conversation's page: its ```image blocks leave "not available yet". A conversation deleted meanwhile: nothing to do.
 * Never throws (BankImages::retry() does not): the async transport retries nothing.
 */
#[AsMessageHandler]
final readonly class BankImagesHandler
{
    public function __construct(
        private ConversationRepository $conversations,
        private BankImages $bankImages,
        private LivePublisher $live,
    ) {
    }

    public function __invoke(BankImagesRequested $message): void
    {
        $conversation = Uuid::isValid($message->conversationId) ? $this->conversations->find(Uuid::fromString($message->conversationId)) : null;
        if (null === $conversation) {
            return;
        }
        if ($this->bankImages->retry($message)) {
            $this->live->refresh($conversation, LivePublisher::CONVERSATION);
        }
    }
}
