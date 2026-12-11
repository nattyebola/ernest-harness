<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Setup, at any point: removes a file of scratch/, so that the agent can only answer from what it remembers.
 */
#[AsTaggedItem('file_deleted')]
final readonly class FileDeleted implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        new Filesystem()->remove($trial->path($arguments['path']));

        return null;
    }
}
