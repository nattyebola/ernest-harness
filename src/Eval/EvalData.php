<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

use function Symfony\Component\String\u;

/**
 * The data the eval files name ("donnees/kermesse", "donnees/cours/lecon.jpg"): always inside evals/, synthetic only. A
 * step that copies some asks for its path here.
 */
final readonly class EvalData
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/evals')]
        private string $evals,
    ) {
    }

    /**
     * @throws \InvalidArgumentException not a directory of evals/
     */
    public function directory(string $name): string
    {
        $path = $this->resolve($name);

        return null !== $path && is_dir($path) ? $path : throw new \InvalidArgumentException(\sprintf('"%s" is not a directory of evals/.', $name));
    }

    /**
     * @throws \InvalidArgumentException not a file of evals/
     */
    public function file(string $name): string
    {
        $path = $this->resolve($name);

        return null !== $path && is_file($path) ? $path : throw new \InvalidArgumentException(\sprintf('"%s" is not a file of evals/.', $name));
    }

    private function resolve(string $name): ?string
    {
        $path = Path::canonicalize($this->evals.'/'.u($name)->trimPrefix('evals/')->toString());

        return Path::isBasePath($this->evals, $path) ? $path : null;
    }
}
