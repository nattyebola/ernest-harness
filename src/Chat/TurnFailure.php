<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * The last turn of a conversation that ended without an answer (TurnProgress::lastFailure()).
 * Shown at the end of the thread until the next message: the store has no trace of it.
 */
final readonly class TurnFailure
{
    public const string FAILED = 'failed';
    public const string CONTEXT_FULL = 'context_full';
    // Sharing limits (App\Sharing\LimitReached): the account's share of the month, the turn's budget, the
    // harness's monthly spend in dollars.
    public const string SHARE_SPENT = 'share_spent';
    public const string TURN_BUDGET = 'turn_budget';
    public const string HARNESS_BUDGET = 'harness_budget';
    // The user stopped the turn (TurnStopped).
    public const string STOPPED = 'stopped';
    // An admin turned the conversation's connector off while the turn ran or waited (TurnStopper).
    public const string MODEL_OFF = 'model_off';

    public function __construct(
        public string $kind,
        // Shown above the failure when the store does not hold it (the turn failed before saving it).
        public ?string $question,
    ) {
    }
}
