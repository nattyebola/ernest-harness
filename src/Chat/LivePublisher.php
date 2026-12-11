<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Conversation;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface as HttpClientException;
use Symfony\UX\Turbo\Helper\TurboStream;

/**
 * Tells the conversation page what changed: a Turbo Stream "live_render" action (assets/turbo/live_render.js),
 * without HTML. Each targeted Live Component re-renders itself from the server (TurnProgress, the message
 * store, the workspace), with the template of a page load: live and reload cannot diverge.
 *
 * Every update is private: only the owner, subscribed with a JWT, receives them.
 */
final readonly class LivePublisher
{
    /** ConversationView: thread, active turns, form. */
    public const string CONVERSATION = 'conversation';
    /** FilesButton: the conversation's file count in its header. */
    public const string FILES = 'files-button';
    /** FileManager: the file manager in the page's modal. */
    public const string FILE_MANAGER = 'file-manager';
    /** ContextButton: the composer's context, the conversation's cost and the owner's share. */
    public const string CONTEXT = 'context-status';
    /** ConversationList: re-sorted when a turn ends (Conversation::touch()). */
    public const string CONVERSATIONS = 'conversation-list';

    /**
     * Id of each tool call's row in the turn, from its announcement on.
     * Key = the ToolCall object (the same from announcement to result): the call id is not enough, Ollama
     * numbers from 0 in each response. Weak: forgotten with the call, at the end of the turn.
     *
     * @var \WeakMap<ToolCall, string>
     */
    private \WeakMap $elementIds;

    public function __construct(
        private HubInterface $hub,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
        $this->elementIds = new \WeakMap();
    }

    public static function turn(string $turnId): string
    {
        return 'turn-'.$turnId;
    }

    /**
     * TurnAnswer, child of the turn: only the text being written, re-rendered at each text tick.
     */
    public static function turnAnswer(string $turnId): string
    {
        return 'turn-answer-'.$turnId;
    }

    /**
     * @param string ...$targets HTML ids of Live Components (constants above, turn())
     */
    public function refresh(Conversation $conversation, string ...$targets): void
    {
        $selector = implode(', ', array_map(static fn (string $id): string => '#'.$id, $targets));
        // An empty <template>: the live_render action (assets/turbo/live_render.js) receives no HTML, only targets.
        $stream = TurboStream::action('live_render', $selector, '');
        try {
            $this->hub->publish(new Update(ConversationTopic::of($conversation), $stream, private: true));
        } catch (MercureRuntimeException $e) {
            // The hub is unreachable (restarting with the php container): a signal is lost, never the turn (paid
            // for) that sent it. The page catches up by itself when it reconnects: it re-renders
            // from the server (CATCH_UP, assets/turbo/live_render.js). A malformed JWT is not caught (thrown before
            // the request); a hub refusing it (4xx: wrong secret) is a configuration bug every signal will meet, so
            // logged as an error, not a lost signal.
            $refused = $e->getPrevious() instanceof HttpClientException;
            $this->logger->log($refused ? LogLevel::ERROR : LogLevel::WARNING, \sprintf('Mercure %s (%s): %s', $refused ? 'hub refused the update, check MERCURE_JWT_SECRET' : 'signal lost', $selector, $e->getPrevious()?->getMessage() ?? $e->getMessage()));
        }
    }

    /**
     * A cost of the conversation changed outside a turn (a reading aloud, a transcription, a cost settled later): the
     * "$" of the bubbles (ConversationView) and the composer's "Context" (its cost and share) show it without a reload.
     */
    public function costChanged(Conversation $conversation): void
    {
        $this->refresh($conversation, self::CONVERSATION, self::CONTEXT);
    }

    public function elementId(ToolCall $toolCall): string
    {
        return $this->elementIds[$toolCall] ??= 'tool-'.Uuid::v4()->toBase58();
    }
}
