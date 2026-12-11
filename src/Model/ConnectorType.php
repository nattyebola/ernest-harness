<?php

declare(strict_types=1);

namespace App\Model;

/**
 * What a connector serves.
 *
 * Chat models: OpenRouter (online, paid, any model it lists) or the local Ollama (ROCm GPU, free, models downloaded on
 * this machine). One ai.yaml agent per type: the connector picks the model at each call. Several of each may exist.
 *
 * Voice: speech (an answer read aloud) and transcription (a question spoken into the
 * microphone), both through OpenRouter's platform. Exactly one connector of each, created with its default model
 * (VoiceConnectors), never deleted, turned off with its switch; never a chat model (ConnectorRepository leaves them
 * out of every chat list).
 */
enum ConnectorType: string
{
    case OpenRouter = 'openrouter';
    case Ollama = 'ollama';
    case Speech = 'speech';
    case Transcription = 'transcription';

    /**
     * The ai.yaml agent that serves the connectors of this type.
     *
     * @throws \LogicException for a voice connector: no agent behind it
     */
    public function agent(): string
    {
        return match ($this) {
            self::OpenRouter => 'open_router',
            self::Ollama => 'ollama',
            self::Speech, self::Transcription => throw new \LogicException(\sprintf('A %s connector has no agent.', $this->value)),
        };
    }

    /**
     * The symfony/ai platform name (ai.yaml "platform").
     */
    public function platform(): string
    {
        return match ($this) {
            self::Ollama => 'ollama',
            self::OpenRouter, self::Speech, self::Transcription => 'openrouter',
        };
    }

    /**
     * Free, on this machine: allowed to every account by default (ModelAvailability), never limited by the sharing.
     */
    public function isLocal(): bool
    {
        return self::Ollama === $this;
    }

    /**
     * A voice connector (speech or transcription), not a chat model.
     */
    public function isVoice(): bool
    {
        return self::Speech === $this || self::Transcription === $this;
    }

    /**
     * @return list<self> the types of chat models (offered in conversations, evals and the console)
     */
    public static function chat(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => !$type->isVoice()));
    }
}
