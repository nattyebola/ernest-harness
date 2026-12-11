<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Check: a file of scratch/ contains a text (case and spacing ignored).
 */
#[AsTaggedItem('file_contains')]
final readonly class FileContains implements EvalStep
{
    public function __construct(
        private Filesystem $filesystem,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        try {
            $content = $this->filesystem->readFile($trial->path($arguments['path']));
        } catch (IOException) {
            return CheckResult::of(false, 'missing');
        }

        return CheckResult::of(AnswerContains::contains($content, $arguments['text']));
    }
}
