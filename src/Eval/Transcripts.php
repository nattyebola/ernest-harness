<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Where a trial's transcript lives: %app.evals_dir%/<label>/<scenario slug>-<number>.txt.
 */
final readonly class Transcripts
{
    public function __construct(
        #[Autowire(param: 'app.evals_dir')]
        private string $directory,
    ) {
    }

    public function pathOf(string $label, string $scenario, int $number): string
    {
        $slug = new AsciiSlugger()->slug($scenario)->lower()->truncate(60)->toString();

        return \sprintf('%s/%s-%d.txt', $this->directoryOf($label), $slug, $number);
    }

    /**
     * The directory of a series' transcripts, always one level under the evals' directory: a series is deleted with
     * it, so "." or ".." would take every series' transcripts, or var/ and its database, along.
     */
    public function directoryOf(string $label): string
    {
        $name = basename($label);
        if (\in_array($name, ['', '.', '..'], true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" cannot name a series\' directory.', $label));
        }

        return \sprintf('%s/%s', $this->directory, $name);
    }
}
