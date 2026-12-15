<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalData;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Setup: copies a directory of evals/ (synthetic data only) into scratch/, under its own name.
 */
#[AsTaggedItem('files_from')]
final readonly class FilesFrom implements EvalStep
{
    public function __construct(
        private EvalData $data,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $source = $this->data->directory($arguments['directory']);
        new Filesystem()->mirror($source, $trial->path(basename($source)));

        return null;
    }
}
