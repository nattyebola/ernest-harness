<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;

/**
 * "Expected" tool error (invalid argument, refused path…).
 *
 * Implementing ToolExecutionExceptionInterface changes what the model sees:
 * instead of a generic "An error occurred", it gets this message and can correct itself.
 * So the message must never contain sensitive information (absolute path, secret…).
 */
class ToolException extends \RuntimeException implements ToolExecutionExceptionInterface
{
    public function getToolCallResult(): string
    {
        return 'Erreur : '.$this->getMessage();
    }
}
