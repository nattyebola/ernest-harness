<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\TurnFailure;
use App\Chat\TurnObserver;
use App\Chat\TurnRetry;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Records what a TurnRunner tells its observer, as short strings.
 */
final class RecordingTurnObserver implements TurnObserver
{
    /** @var list<string> */
    public array $events = [];

    /**
     * @param \Closure(): bool|null $stop     answers stopRequested(), never a stop by default
     * @param string                $stopKind answers stopKind()
     */
    public function __construct(
        private readonly ?\Closure $stop = null,
        private readonly string $stopKind = TurnFailure::STOPPED,
    ) {
    }

    public function beforeModelCall(): void
    {
        $this->events[] = 'model';
    }

    public function beforeToolCall(ToolCall $call): void
    {
        $this->events[] = 'tool:'.$call->getName();
    }

    public function text(string $text, bool $complete): void
    {
        $this->events[] = ($complete ? 'complete:' : 'text:').$text;
    }

    public function retrying(TurnRetry $retry): void
    {
        $this->events[] = 'retry:'.$retry->guard;
    }

    public function stopRequested(): bool
    {
        return $this->stop instanceof \Closure && ($this->stop)();
    }

    public function stopKind(): string
    {
        return $this->stopKind;
    }
}
