<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Setup: a file in scratch/ with the step's block of text.
 */
#[AsTaggedItem('file_containing')]
final readonly class FileContaining implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        new Filesystem()->dumpFile($trial->path($arguments['path']), ($text ?? throw new \InvalidArgumentException('This step needs a block of text (""").'))."\n");

        return null;
    }
}
