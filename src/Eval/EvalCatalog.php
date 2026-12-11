<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

/**
 * The project's eval files (evals/*.feature): the only ones the admin can queue, never a path typed in a form.
 */
final readonly class EvalCatalog
{
    public function __construct(
        private EvalLoader $loader,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    /**
     * @return array<string, EvalFeature> relative path ("evals/bulletins.feature") => file, sorted by path; a file
     *                                    that does not load is left out (EvalFilesTest fails on it anyway)
     */
    public function all(): array
    {
        $files = [];
        foreach (new Finder()->files()->in($this->projectDir.'/evals')->depth(0)->name('*.feature') as $file) {
            $path = $file->getPathname();
            $relative = Path::makeRelative($path, $this->projectDir);
            try {
                $files[$relative] = $this->loader->load($path)->withFile($relative);
            } catch (EvalFileError) {
                continue;
            }
        }
        ksort($files);

        return $files;
    }

    public function get(string $relative): ?EvalFeature
    {
        return $this->all()[$relative] ?? null;
    }
}
