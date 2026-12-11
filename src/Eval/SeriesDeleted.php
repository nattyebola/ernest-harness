<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * The trial's series was deleted from the admin page "Evals". Before the trial started: nothing is run. During it: its
 * calls are paid (model_call rows stay) but nothing else of it is kept (no trial row, its turn_metrics and transcript
 * removed), so nothing is left without a series.
 */
final class SeriesDeleted extends \RuntimeException
{
    public function __construct(string $label)
    {
        parent::__construct(\sprintf('Eval series "%s" no longer exists.', $label));
    }
}
