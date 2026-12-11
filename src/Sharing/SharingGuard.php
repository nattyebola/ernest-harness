<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Chat\CurrentConversation;
use App\Entity\Conversation;
use App\Model\ModelSelection;
use App\OpenRouter\Transcription\TranscriptionModel;
use Symfony\AI\Platform\Bridge\OpenRouter\SpeechModel;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Checks the sharing limits right before every model call (symfony/ai dispatches InvocationEvent before the HTTP
 * request): agent rounds, the harness's retries and compaction summaries alike. A limit reached throws
 * LimitReached, so the call is never made and nothing is spent; the worker closes the turn with a note.
 *
 * At most one call goes over a limit: the one that crossed it, whose tokens are only known once it is answered.
 * Free models (local) are never checked. The console has no account: only the harness's dollars apply there.
 * Voice calls are checked without the turn's budget: reading an answer aloud (a
 * SpeechModel, TurnSpeech) comes after its turn, and a long answer must not go unread because its turn was dear; a
 * question spoken into the microphone (a TranscriptionModel, Transcriber) comes before its turn, for the account
 * (CurrentConversation::owner(), with or without a conversation yet).
 */
#[AsEventListener(priority: 100)]
final readonly class SharingGuard
{
    public function __construct(
        private Sharing $sharing,
        private CurrentConversation $current,
        private ModelSelection $selection,
    ) {
    }

    public function __invoke(InvocationEvent $event): void
    {
        $agent = $this->selection->connectorFor($event->getModel()->getName());
        $voice = $event->getModel() instanceof SpeechModel || $event->getModel() instanceof TranscriptionModel;
        $turnId = $this->current->get() instanceof Conversation && !$voice ? $this->current->turnId() : null;

        $this->sharing->check($this->current->owner(), $turnId, $agent);
    }
}
