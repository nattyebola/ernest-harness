<?php

declare(strict_types=1);

namespace App\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The harness's first "hook": the Toolbox emits an event before and after each tool call.
 *
 * Here we only observe ("agent" log channel, shown in the console).
 * The same hook point will later serve to deny a call (ToolCallRequested::deny())
 * or to broadcast it to the browser through Mercure. No state: worker-mode compatible.
 */
final readonly class ToolCallTracer
{
    public function __construct(
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onRequested(ToolCallRequested $event): void
    {
        $call = $event->getToolCall();
        $this->logger->info(\sprintf('→ %s(%s)', $call->getName(), $this->encode($call->getArguments())));
    }

    #[AsEventListener]
    public function onSucceeded(ToolCallSucceeded $event): void
    {
        $content = $event->getResult()->getResult();
        $text = \is_string($content) ? $content : $this->encode($content);
        $this->logger->info(\sprintf('← %s: %d characters sent back to the model', $event->getDefinition()->getName(), mb_strlen($text)));
    }

    #[AsEventListener]
    public function onFailed(ToolCallFailed $event): void
    {
        $this->logger->warning(\sprintf('✗ %s: %s', $event->getDefinition()->getName(), $event->getException()->getMessage()));
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '?';
    }
}
