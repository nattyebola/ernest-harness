<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Security\ConversationVoter;
use App\Sharing\LimitReached;
use App\Voice\AccountSpeech;
use App\Voice\TurnSpeech;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;

/**
 * One chunk of a turn's answer read aloud, fetched by the bubble's 🔊 (speech_controller.js) while the one before it
 * plays. A paid call the first time only (TurnSpeech keeps the audio).
 *
 * A GET without CSRF token, like the admin's voice sample: the owner only, and a cross-site <audio> or fetch does not
 * carry the session cookie (SameSite=Lax), and a top-level navigation, which does, needs the conversation's and the
 * turn's UUIDs, which another site cannot guess.
 *
 * The browser keeps a chunk a day: the URL carries "v" (AccountSpeech::version(), ignored here), so that another voice
 * or language is another URL, never the copy read with the former one.
 */
final class ConversationSpeechController extends AbstractController
{
    #[Route('/conversations/{id}/turns/{turn}/speech/{index}', name: 'chat_speech', requirements: ['turn' => Requirement::UUID, 'index' => Requirement::DIGITS], methods: ['GET'])]
    #[IsGranted(ConversationVoter::ACCESS, 'conversation')]
    // A chunk a day in the browser's own cache (404 too: a chunk that is not there never will be).
    #[Cache(maxage: 86400, public: false)]
    public function __invoke(Request $request, Conversation $conversation, string $turn, int $index, TurnSpeech $speech, AccountSpeech $account, LoggerInterface $logger, #[CurrentUser] User $user): Response
    {
        if (!$account->allows($user)) {
            throw $this->createAccessDeniedException();
        }

        // PHP locks the session file for the whole request: closed before a chunk may be synthesized (seconds at
        // OpenRouter), so that the page's other requests (live re-renders, "Send", "Stop") are not held behind it.
        $request->getSession()->save();

        try {
            $path = $speech->path($conversation, $turn, $index);
        } catch (\OutOfRangeException) {
            throw $this->createNotFoundException();
        } catch (LimitReached) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        } catch (LockConflictedException) {
            // Another request is still synthesizing it (TurnSpeech::LOCK_WAIT): the next click finds it on disk.
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (PlatformException|HttpException|\InvalidArgumentException $e) {
            // HttpException: OpenRouter unreachable, or an answer that is not JSON (the platform wraps neither).
            $logger->warning('Answer not read aloud (turn {turn}, chunk {index}): {error}', ['turn' => $turn, 'index' => $index, 'error' => $e->getMessage()]);

            return new Response('', Response::HTTP_BAD_GATEWAY);
        }

        return new BinaryFileResponse($path, headers: ['Content-Type' => 'audio/mpeg']);
    }
}
