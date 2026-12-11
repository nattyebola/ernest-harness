<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * An eval file (.feature), loaded: its language, the number of runs it asks for, its scenarios.
 */
final readonly class EvalFeature
{
    /**
     * @param string             $file      as given to eval:run (relative to the project when it is inside)
     * @param string             $language  the file's Gherkin language ("# language: fr"), also the conversation's
     * @param int|null           $runs      from its @runs:N tag (or the translated word, "@essais:N"), if any
     * @param list<EvalScenario> $scenarios
     */
    public function __construct(
        public string $title,
        public string $file,
        public string $language,
        public ?int $runs,
        public array $scenarios,
    ) {
    }

    /**
     * The same file, named as the report shows it (relative to the project).
     */
    public function withFile(string $file): self
    {
        return new self($this->title, $file, $this->language, $this->runs, $this->scenarios);
    }
}
