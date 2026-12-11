<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A guard of the harness: checks the agent's answer once the agent call has ended, and asks for a retry if it refuses
 * it. Each implementation is a service named and ordered by #[AsTaggedItem('<name>', priority: …)]
 * (highest first); TurnRunner runs each one at most once per turn, within a common retry budget.
 *
 * Adding a guard = one class, plus its note in the thread ("chat.guard.<name>", messages domain, en + fr).
 */
#[AutoconfigureTag(self::TAG)]
interface AnswerGuard
{
    public const string TAG = 'app.answer_guard';

    /**
     * Null if the answer passes; otherwise the retry to send. Called inside the owner's locale (LocaleSwitcher).
     */
    public function check(GuardedTurn $turn): ?GuardRetry;
}
