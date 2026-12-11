<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;

/**
 * A command that could not run because the harness or the sandbox broke, not because of the command: told only "An
 * error occurred", a model concluded the files did not exist.
 *
 * The model reads the translated note as is (prompts domain, agent.tool.internal_failure), never the cause: the cause
 * stays in the previous exception, logged by the toolbox.
 */
final class InternalFailure extends \RuntimeException implements ToolExecutionExceptionInterface
{
    public function __construct(private readonly string $note, \Throwable $previous)
    {
        parent::__construct('Internal failure while running a command: '.$previous->getMessage(), previous: $previous);
    }

    public function getToolCallResult(): string
    {
        return $this->note;
    }
}
