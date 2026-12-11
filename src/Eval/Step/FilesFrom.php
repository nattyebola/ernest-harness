<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

use function Symfony\Component\String\u;

/**
 * Setup: copies a directory of evals/ (synthetic data only) into scratch/, under its own name.
 */
#[AsTaggedItem('files_from')]
final readonly class FilesFrom implements EvalStep
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/evals')]
        private string $evals,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $source = Path::canonicalize($this->evals.'/'.u($arguments['directory'])->trimPrefix('evals/')->toString());
        if (!Path::isBasePath($this->evals, $source) || !is_dir($source)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a directory of evals/.', $arguments['directory']));
        }
        new Filesystem()->mirror($source, $trial->path(basename($source)));

        return null;
    }
}
