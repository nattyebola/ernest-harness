<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\CheckResult;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Check: the agent left a file in scratch/.
 */
#[AsTaggedItem('file_exists')]
final readonly class FileExists implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): CheckResult
    {
        // is_file(): Filesystem::exists() would also accept a directory of that name.
        return CheckResult::of(is_file($trial->path($arguments['path'])));
    }
}
