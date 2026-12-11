<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One phrase of the evals' vocabulary. Each implementation is a service named by #[AsTaggedItem('<key>')]; its
 * phrases are the translations of "step.<key>" in the "evals" domain (en + fr), where {name} marks an argument.
 *
 * A setup or action step returns null; a check returns its CheckResult. An exception fails the trial (WRONG).
 */
#[AutoconfigureTag(self::TAG)]
interface EvalStep
{
    public const string TAG = 'app.eval_step';

    /**
     * @param array<string, string> $arguments the {name} values of the phrase
     * @param string|null           $text      the step's block of text ("""), if any
     */
    public function run(Trial $trial, array $arguments, ?string $text): ?CheckResult;
}
