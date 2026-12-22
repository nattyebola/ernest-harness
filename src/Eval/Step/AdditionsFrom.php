<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalData;
use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Model\ModelChoice;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Setup: a file of evals/ as the trial's additional instructions, instead of the admins' (page "System prompt"),
 * whether the series runs with them or not. The prompt they follow stays the one the series froze.
 */
#[AsTaggedItem('additions_from')]
final readonly class AdditionsFrom implements EvalStep
{
    public function __construct(
        private ModelChoice $choice,
        private EvalData $data,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $this->choice->replaceAdditions([$trial->locale => trim(new Filesystem()->readFile($this->data->file($arguments['file'])))]);

        return null;
    }
}
