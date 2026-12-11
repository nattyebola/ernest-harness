<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Setup: packs a directory of scratch/ into a zip (under the directory's name), then deletes the directory, so that
 * the model has to extract it itself (a real failure: extract, then grep).
 */
#[AsTaggedItem('archived')]
final readonly class Archived implements EvalStep
{
    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $directory = $trial->path($arguments['directory']);
        $zip = new \ZipArchive();
        if (!is_dir($directory) || true !== $zip->open($trial->path($arguments['archive']), \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException(\sprintf('Cannot archive "%s" into "%s".', $arguments['directory'], $arguments['archive']));
        }
        foreach (new Finder()->files()->in($directory)->sortByName() as $file) {
            $zip->addFile($file->getPathname(), basename($directory).'/'.$file->getRelativePathname());
        }
        $zip->close();
        new Filesystem()->remove($directory);

        return null;
    }
}
