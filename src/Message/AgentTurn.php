<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A conversation turn to process in the background (Messenger worker).
 *
 * Carries only identifiers and the text: the handler reloads the rest,
 * so that it never works on stale state.
 */
#[AsMessage('async')]
final readonly class AgentTurn
{
    public function __construct(
        public string $conversationId,
        // Id of the answer bubble already shown in the browser, which the worker will fill.
        public string $turnId,
        public string $text,
        /** @var array<mixed>|null answers to the agent's ```choices blocks (ChoiceAnswers::toMetadata()), kept with the question */
        public ?array $answers = null,
        /** @var list<string> the photos and PDFs joined to the question ("scratch/cours.jpg"), described by the worker (App\Attachment) */
        public array $attachments = [],
    ) {
    }
}
