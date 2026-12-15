<?php

declare(strict_types=1);

namespace App\Command;

use App\Workspace\Workspace;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\String\u;

/**
 * Work directories of console conversations without --user (_shared/conversations/{uuid}/): no database record
 * deletes them, so they would pile up. A directory goes when nothing in it changed for N days.
 *
 * An eval trial's library ({uuid}-library, EvalRunner) left there by a crash goes the same way.
 *
 * Users' directories are never touched here: they go with their conversation or their account.
 */
#[AsCommand(name: 'app:workspace:prune', description: 'Deletes the shared work directories of console conversations left untouched for N days')]
final readonly class WorkspacePruneCommand
{
    public function __construct(
        private Workspace $workspace,
        private Filesystem $filesystem,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Age in days of the most recent change below which a directory is kept')] int $days = 30,
        #[Option(description: 'Lists what would be deleted, deletes nothing')] bool $dryRun = false,
    ): int {
        if ($days < 1) {
            $io->error('--days must be at least 1.');

            return Command::INVALID;
        }

        $root = $this->workspace->directoryOf(null).'/'.Workspace::CONVERSATIONS;
        if (!$this->filesystem->exists($root)) {
            $io->success('Nothing to prune.');

            return Command::SUCCESS;
        }

        $limit = $this->clock->now()->getTimestamp() - $days * 86400;
        $pruned = [];
        // Only directories named after a conversation: anything else put there by hand stays.
        foreach (new Finder()->directories()->in($root)->depth(0)->ignoreDotFiles(false) as $directory) {
            if (!Uuid::isValid(u($directory->getFilename())->trimSuffix(Workspace::TRIAL_LIBRARY_SUFFIX)->toString())) {
                continue;
            }
            try {
                $lastChange = $this->lastChange($directory->getPathname());
            } catch (AccessDeniedException) {
                // An unreadable subdirectory hides its dates: keep the whole directory rather than guess.
                $io->warning(\sprintf('%s: unreadable content, kept.', $directory->getFilename()));
                continue;
            }
            if ($lastChange < $limit) {
                $pruned[] = $directory->getFilename();
                if (!$dryRun) {
                    // Filesystem::remove does not follow links.
                    $this->filesystem->remove($directory->getPathname());
                }
            }
        }

        if ([] !== $pruned) {
            $io->listing($pruned);
        }
        $io->success(\sprintf('%s: %d.', $dryRun ? 'Directories that would be deleted' : 'Directories deleted', \count($pruned)));

        return Command::SUCCESS;
    }

    /**
     * Most recent modification time in the tree, links included but never followed (lstat).
     */
    private function lastChange(string $directory): int
    {
        $latest = $this->mtime($directory);
        foreach (new Finder()->in($directory)->ignoreDotFiles(false)->ignoreVCS(false) as $entry) {
            $latest = max($latest, $this->mtime($entry->getPathname()));
        }

        return $latest;
    }

    private function mtime(string $path): int
    {
        $stat = lstat($path);

        // Unreadable: treated as recent, so that it is kept.
        return false === $stat ? \PHP_INT_MAX : $stat['mtime'];
    }
}
