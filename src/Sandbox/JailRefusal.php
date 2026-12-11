<?php

declare(strict_types=1);

namespace App\Sandbox;

/**
 * A request the jail refuses for a reason the model can act on: $reason is the code the worker tells it in the turn's
 * language (RunCommand), the message is for logs. Any other refusal is a mistake of the harness, not the model's.
 */
final class JailRefusal extends \InvalidArgumentException
{
    public const string COMMAND_INVALID = 'command_invalid';
    public const string WORKDIR_INVALID = 'workdir_invalid';
    public const array REASONS = [self::COMMAND_INVALID, self::WORKDIR_INVALID];

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function invalidCommand(): self
    {
        return new self(self::COMMAND_INVALID, 'Invalid command (non-empty text, 10,000 bytes at most).');
    }

    public static function invalidWorkDirectory(): self
    {
        return new self(self::WORKDIR_INVALID, 'The working directory is not a plain directory.');
    }
}
