<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\Trial;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;

/**
 * The bash commands the agent ran during a trial (run_command calls, from its history), in order.
 */
final readonly class Commands
{
    public function __construct(
        private MessageStoreInterface $store,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(Trial $trial): array
    {
        $commands = [];
        foreach ($this->store->load($trial->conversationId)->getMessages() as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }
            foreach ($message->getToolCalls() as $call) {
                $command = $call->getArguments()['command'] ?? null;
                if ('run_command' === $call->getName() && \is_string($command)) {
                    $commands[] = $command;
                }
            }
        }

        return $commands;
    }
}
