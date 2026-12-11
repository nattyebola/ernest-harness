<?php

declare(strict_types=1);

namespace App\Voice;

use App\Chat\CurrentConversation;
use App\Entity\Conversation;
use App\Entity\User;
use App\OpenRouter\ModelCallRecorder;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A question spoken into the microphone, as text: through symfony/ai's
 * OpenRouter platform (OpenRouterPlatform sends a TranscriptionModel to /api/v1/audio/transcriptions), with the
 * account's transcription connector, in the account's language, hesitations removed (Fillers).
 *
 * The call is made for the account (CurrentConversation): SharingGuard checks its share before it, ModelCallRecorder
 * records the exact cost after it, in tokens at the input price of the conversation's model, or of the model chosen
 * for a conversation that does not exist yet. The audio is never kept: it only lives in this request.
 */
final readonly class Transcriber
{
    public function __construct(
        #[Autowire(service: 'ai.platform.openrouter')]
        private PlatformInterface $platform,
        private AccountTranscription $account,
        private CurrentConversation $current,
    ) {
    }

    /**
     * @param string $connector the model the conversation has, or will have (ModelCatalog name)
     *
     * @throws \Symfony\AI\Platform\Exception\ExceptionInterface          when OpenRouter refuses or fails
     * @throws \Symfony\Contracts\HttpClient\Exception\ExceptionInterface when OpenRouter cannot be reached or answers no JSON
     * @throws \App\Sharing\LimitReached                                  when a sharing limit is reached
     * @throws \InvalidArgumentException                                  without a model
     */
    public function transcribe(User $user, Audio $audio, ?Conversation $conversation, string $connector): Transcription
    {
        $transcription = $this->account->connector();
        $model = $transcription->getModel();
        $provider = $transcription->getProviders()[0] ?? null;
        if (null === $model || '' === $model || null === $provider) {
            throw new \InvalidArgumentException('No transcription model.');
        }

        if ($conversation instanceof Conversation) {
            $this->current->set($conversation);
        } else {
            $this->current->forAccount($user, $connector);
        }
        try {
            $result = $this->platform->invoke($model, $audio, [
                'language' => $user->getLocale(),
                // One provider pinned, no fallback, as for the chat connectors.
                'provider' => ['only' => [$provider], 'allow_fallbacks' => false],
            ])->getResult();
        } finally {
            $this->current->reset();
        }

        $call = $result->getMetadata()->get(ModelCallRecorder::CALL_ID);
        $text = $result->getContent();

        return new Transcription(Fillers::strip(\is_string($text) ? $text : ''), \is_int($call) ? $call : null);
    }
}
