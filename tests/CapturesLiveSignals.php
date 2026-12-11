<?php

declare(strict_types=1);

namespace App\Tests;

use App\Chat\ConversationTopic;
use App\Entity\Conversation;

/**
 * The live_render signals LivePublisher sent to a conversation's page. In the test environment, every HTTP client
 * answers through MockOllama, the Mercure hub's too: its POSTs are read from MockOllama::$requests (emptied by
 * MockOllama::reset()).
 */
trait CapturesLiveSignals
{
    /**
     * @return list<string> the targets of each signal sent to the conversation's topic, in order ("#conversation, #context-status")
     */
    private function liveTargets(Conversation $conversation): array
    {
        $targets = [];
        foreach (MockOllama::$requests as $request) {
            if (!str_ends_with($request['url'], '/.well-known/mercure')) {
                continue;
            }
            parse_str($request['body'], $update);
            $data = $update['data'] ?? '';
            if (ConversationTopic::of($conversation) === ($update['topic'] ?? null) && \is_string($data) && 1 === preg_match('/targets="([^"]*)"/', $data, $match)) {
                $targets[] = html_entity_decode($match[1], \ENT_QUOTES);
            }
        }

        return $targets;
    }
}
