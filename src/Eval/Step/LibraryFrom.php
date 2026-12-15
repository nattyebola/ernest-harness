<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use App\Workspace\Workspace;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

use function Symfony\Component\String\u;

/**
 * Setup: copies a directory of evals/ (synthetic data only) into the trial's own library, under its own name: the model
 * reads it at /library/admin, as an account reads the admins' documents. Without this step, a trial has no library.
 */
#[AsTaggedItem('library_from')]
final readonly class LibraryFrom implements EvalStep
{
    public function __construct(
        private Workspace $workspace,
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
        new Filesystem()->mirror($source, $this->workspace->trialLibraryOf($trial->conversationId).'/'.basename($source));

        return null;
    }
}
