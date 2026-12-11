<?php

declare(strict_types=1);

namespace App\Context;

/**
 * Writes the summary of part of a conversation, with the given model.
 */
interface Summarizer
{
    public function summarize(string $model, string $prompt): string;
}
