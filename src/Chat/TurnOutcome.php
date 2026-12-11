<?php

declare(strict_types=1);

namespace App\Chat;

use App\Context\ContextOverflow;
use App\Sharing\LimitReached;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;

/**
 * How a turn ended, as the harness knows it by itself: technical only,
 * it says nothing about whether the answer was right (that is what the evals and, later, the user's feedback are for).
 */
final class TurnOutcome
{
    public const string ANSWERED = 'answered';
    // Still empty after the EmptyAnswer retry.
    public const string EMPTY = 'empty';
    // The agent hit max_tool_calls (ai.yaml) without answering.
    public const string TOOL_LIMIT = 'tool_limit';
    // Same names as TurnFailure, so that the two read alike.
    public const string CONTEXT_FULL = TurnFailure::CONTEXT_FULL;
    public const string SHARE_SPENT = TurnFailure::SHARE_SPENT;
    public const string TURN_BUDGET = TurnFailure::TURN_BUDGET;
    public const string HARNESS_BUDGET = TurnFailure::HARNESS_BUDGET;
    public const string STOPPED = TurnFailure::STOPPED;
    public const string MODEL_OFF = TurnFailure::MODEL_OFF;
    public const string FAILED = TurnFailure::FAILED;

    public static function ofText(string $text): string
    {
        return '' === trim($text) ? self::EMPTY : self::ANSWERED;
    }

    public static function ofError(\Throwable $error): string
    {
        if ($error instanceof TurnStopped) {
            return $error->kind;
        }
        $limit = LimitReached::in($error);
        if ($limit instanceof LimitReached) {
            return $limit->kind;
        }
        if (ContextOverflow::isCausedBy($error)) {
            return self::CONTEXT_FULL;
        }
        for ($e = $error; $e instanceof \Throwable; $e = $e->getPrevious()) {
            if ($e instanceof MaxIterationsExceededException) {
                return self::TOOL_LIMIT;
            }
        }

        return self::FAILED;
    }
}
