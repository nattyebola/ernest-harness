<?php

declare(strict_types=1);

namespace App\Sandbox;

/**
 * A lock was held for longer than a request may wait (Jail: the conversation's, or the sandbox's to start or stop a
 * jail), or the sandbox has no room left for another session. The sandbox speaks no language: $reason is the code the
 * worker tells the model in the turn's language (RunCommand), the message is for logs.
 */
final class JailBusy extends \RuntimeException
{
    public const string BUSY = 'busy';
    public const string FULL = 'full';
    public const array REASONS = [self::BUSY, self::FULL];

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function busy(): self
    {
        return new self(self::BUSY, 'The conversation\'s shell is busy with another command.');
    }

    public static function full(): self
    {
        return new self(self::FULL, 'No room for another session: too many conversations are running commands at once.');
    }
}
