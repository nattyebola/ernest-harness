<?php

declare(strict_types=1);

namespace App\Eval;

use Behat\Gherkin\Dialect\CucumberDialectProvider;
use Behat\Gherkin\Lexer;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\OutlineNode;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\ScenarioInterface;
use Behat\Gherkin\Node\StepNode;
use Behat\Gherkin\Parser;

/**
 * Reads an eval file (Gherkin, any language Cucumber knows; the vocabulary exists in en and fr) and matches every step
 * to the vocabulary before anything runs: a mistyped phrase is reported with its line, not after ten model calls.
 */
final readonly class EvalLoader
{
    public function __construct(
        private Phrases $phrases,
    ) {
    }

    /**
     * @throws EvalFileError
     */
    public function load(string $file): EvalFeature
    {
        try {
            $feature = new Parser(new Lexer(new CucumberDialectProvider()))->parseFile($file);
        } catch (\Throwable $e) {
            throw new EvalFileError($file, [$e->getMessage()], $e);
        }
        if (!$feature instanceof FeatureNode) {
            throw new EvalFileError($file, ['No "Feature" in the file.']);
        }
        $language = $feature->getLanguage();
        $errors = [];
        $background = $feature->getBackground()?->getSteps() ?? [];

        $scenarios = [];
        foreach ($feature->getScenarios() as $scenario) {
            foreach ($this->expand($scenario) as [$title, $steps]) {
                $calls = [];
                foreach ([...$background, ...$steps] as $step) {
                    $call = $this->call($language, $step);
                    if ($call instanceof EvalStepCall) {
                        $calls[] = $call;
                    } else {
                        $errors[] = \sprintf('line %d: unknown phrase "%s"', $step->getLine(), $step->getText());
                    }
                }
                $scenarios[] = new EvalScenario($title, $calls);
            }
        }
        if ([] !== $errors) {
            $errors[] = 'Known phrases ('.$language.'): '.implode(' / ', $this->phrases->all($language));
            throw new EvalFileError($file, array_values(array_unique($errors)));
        }
        if ([] === $scenarios) {
            throw new EvalFileError($file, ['No scenario in the file.']);
        }

        return new EvalFeature((string) $feature->getTitle(), $file, $language, $this->runs($feature->getTags(), $language), $scenarios);
    }

    /**
     * A scenario, or each row of an outline's examples as its own scenario.
     *
     * @return list<array{string, array<StepNode>}>
     */
    private function expand(ScenarioInterface $scenario): array
    {
        if (!$scenario instanceof OutlineNode) {
            return [[(string) $scenario->getTitle(), $scenario->getSteps()]];
        }

        $examples = [];
        foreach ($scenario->getExamples() as $example) {
            $examples[] = [$scenario->getTitle().' — '.$example->getTitle(), $example->getSteps()];
        }

        return $examples;
    }

    private function call(string $language, StepNode $step): ?EvalStepCall
    {
        $matched = $this->phrases->match($language, $step->getText());
        if (null === $matched) {
            return null;
        }
        $text = null;
        foreach ($step->getArguments() as $argument) {
            if ($argument instanceof PyStringNode) {
                $text = $argument->getRaw();
            }
        }

        return new EvalStepCall($matched[0], $matched[1], $text, $step->getKeyword().' '.$step->getText(), $step->getLine());
    }

    /**
     * @param array<string> $tags
     */
    private function runs(array $tags, string $language): ?int
    {
        $words = array_unique(['runs', $this->phrases->word('tag.runs', $language)]);
        foreach ($tags as $tag) {
            foreach ($words as $word) {
                if (1 === preg_match('/^'.preg_quote($word, '/').':(\d+)$/u', $tag, $match)) {
                    return max(1, (int) $match[1]);
                }
            }
        }

        return null;
    }
}
