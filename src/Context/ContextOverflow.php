<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Platform\Exception\ExceedContextSizeException;

/**
 * The model refused the request: it exceeds its context window.
 *
 * Anthropic: ExceedContextSizeException. Ollama (truncate:false, see OllamaStrictContextClient): error 400
 * "request (N tokens) exceeds the available context size", raised as a BadRequestException.
 */
final class ContextOverflow
{
    public static function isCausedBy(\Throwable $error): bool
    {
        for ($e = $error; $e instanceof \Throwable; $e = $e->getPrevious()) {
            if ($e instanceof ExceedContextSizeException || str_contains($e->getMessage(), 'exceeds the available context size')) {
                return true;
            }
        }

        return false;
    }
}
