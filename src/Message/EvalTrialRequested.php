<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * One trial of a queued eval series (EvalQueue), run by the worker after the chat's turns (transport "background").
 * The scenario is named by its title, not its position: the file may have changed since the series was queued.
 */
#[AsMessage('background')]
final readonly class EvalTrialRequested
{
    public function __construct(
        public int $seriesId,
        public string $file,
        public string $scenario,
        public int $number,
        // Times it was put back in the queue after the provider's rate limit (App\Eval\TrialRateLimited).
        public int $requeues = 0,
    ) {
    }
}
