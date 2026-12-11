<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\Summarizer;

/**
 * Fake summariser: records the prompts (and the model) it receives and answers a fixed text (or fails).
 */
final class RecordingSummarizer implements Summarizer
{
    /** @var list<string> */
    public array $prompts = [];

    /** @var list<string> */
    public array $models = [];

    public function __construct(
        private readonly string $answer = '- résumé des vieux tours',
        private readonly bool $fail = false,
    ) {
    }

    public function summarize(string $model, string $prompt): string
    {
        $this->models[] = $model;
        $this->prompts[] = $prompt;

        if ($this->fail) {
            throw new \RuntimeException('model unavailable');
        }

        return $this->answer;
    }
}
