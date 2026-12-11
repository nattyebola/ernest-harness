<?php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\LivePublisher;
use App\Entity\Conversation;
use App\Entity\User;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Security\ConversationVoter;
use App\Sharing\LimitReached;
use App\Voice\AccountTranscription;
use App\Voice\Transcriber;
use App\Voice\TranscriptionRequest;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A question spoken into the microphone, sent by the composer's microphone button (microphone_controller.js) and
 * answered with its text: {"text": "…", "call": <ModelCall id>|null}, or
 * {"error": "<translated message>"}. The composer then places the text in the text area or sends it, as the account
 * wants (TranscriptionAction); the call id goes with the message, which brings the cost to its turn (MessageSender).
 *
 * Multipart POST: "audio" (as the browser recorded it: webm, mp4…, never kept), and "conversation" (an existing
 * conversation) or "connector" (the model chosen for a new one): the cost is priced at that model.
 *
 * Cross-site requests: the session cookie is SameSite=Lax (never sent with a cross-site POST), and the request must
 * carry the X-Microphone header, which a cross-site page cannot send without a CORS preflight, which is refused.
 */
final class TranscriptionController extends AbstractController
{
    public const string HEADER = 'X-Microphone';
    /** A minute of speech is well under 1 MB (webm/opus, mp4/aac); the browser stops recording at 60 s. */
    public const int MAX_BYTES = 5 * 1024 * 1024;

    #[Route('/transcription', name: 'chat_transcription', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    // Per account; consumed once the arguments are resolved (the key reads one), before any check below
    #[RateLimit('transcriptions', key: new Expression('"user-" ~ args["user"].getId()'))]
    public function __invoke(
        Request $request,
        AccountTranscription $account,
        Transcriber $transcriber,
        ModelAvailability $availability,
        ModelCatalog $catalog,
        EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
        LoggerInterface $logger,
        LivePublisher $live,
        #[CurrentUser]
        User $user,
        // No constraints on the attribute: its failures would answer Symfony's own 422, and the microphone shows
        // the translated {"error"} of this controller, checked below.
        #[MapUploadedFile]
        ?UploadedFile $audio = null,
        #[MapRequestPayload(mapWhenEmpty: true)]
        TranscriptionRequest $payload = new TranscriptionRequest(),
        ?RateLimitExceededException $rateLimited = null,
    ): JsonResponse {
        if (!$account->allows($user)) {
            throw $this->createAccessDeniedException();
        }
        if (!$request->headers->has(self::HEADER)) {
            return new JsonResponse(['error' => 'Missing '.self::HEADER.' header.'], Response::HTTP_BAD_REQUEST);
        }
        $error = static fn (string $key, int $status): JsonResponse => new JsonResponse(['error' => $translator->trans($key)], $status);
        if ($rateLimited instanceof RateLimitExceededException) {
            return $error('chat.rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (!$audio instanceof UploadedFile || !$audio->isValid() || $audio->getSize() > self::MAX_BYTES) {
            return $error('chat.microphone_failed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $format = $this->audioFormat($audio);
        if (null === $format) {
            return $error('chat.microphone_failed', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $conversation = null;
        $id = $payload->conversation;
        if ('' !== $id) {
            $conversation = Uuid::isValid($id) ? $entityManager->find(Conversation::class, Uuid::fromString($id)) : null;
            if (!$conversation instanceof Conversation) {
                throw $this->createNotFoundException();
            }
            $this->denyAccessUnlessGranted(ConversationVoter::ACCESS, $conversation);
        }
        // The model the cost is priced at: the conversation's, else the one chosen for the new conversation.
        $connector = $conversation?->getConnector() ?? $payload->connector;
        if (!$conversation instanceof Conversation && !$availability->isAvailableFor($user, $connector)) {
            $connector = $catalog->defaultName() ?? '';
        }

        // PHP locks the session file for the whole request: closed before the seconds spent at OpenRouter, so that the
        // page's other requests (live re-renders, "Send", "Stop") are not held behind it.
        $request->getSession()->save();

        try {
            $transcription = $transcriber->transcribe($user, new Audio($audio->getContent(), $format), $conversation, $connector);
        } catch (\Throwable $e) {
            $limit = LimitReached::in($e);
            if ($limit instanceof LimitReached) {
                return $error('chat.'.$limit->kind, Response::HTTP_TOO_MANY_REQUESTS);
            }
            // HttpException: OpenRouter unreachable, or an answer that is not JSON (the platform wraps neither).
            if (!$e instanceof PlatformException && !$e instanceof HttpException && !$e instanceof \InvalidArgumentException) {
                throw $e;
            }
            $logger->warning('Question not transcribed: {error}', ['error' => $e->getMessage()]);

            return $error('chat.microphone_failed', Response::HTTP_BAD_GATEWAY);
        }

        if ($conversation instanceof Conversation) {
            // Its cost, at once in the composer's "Context" (the conversation's total and the share), also when the
            // text is placed in the text area rather than sent (the composer's text is a Live model: kept).
            $live->costChanged($conversation);
        }

        return new JsonResponse(['text' => $transcription->text, 'call' => $transcription->call]);
    }

    /**
     * The recording's MIME type, from its content (webm audio is often detected as "video/webm"), else as the
     * browser declared it; null when it is not audio.
     */
    private function audioFormat(UploadedFile $upload): ?string
    {
        foreach ([$upload->getMimeType(), $upload->getClientMimeType()] as $type) {
            if (\is_string($type) && (str_starts_with($type, 'audio/') || \in_array($type, ['video/webm', 'video/mp4', 'video/ogg'], true))) {
                return $type;
            }
        }

        return null;
    }
}
