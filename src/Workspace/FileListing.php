<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * The first entries of a directory, and how many there are in all.
 */
final readonly class FileListing
{
    /**
     * @param list<WorkspaceEntry> $entries
     */
    public function __construct(
        public array $entries,
        public int $total,
    ) {
    }

    public function hidden(): int
    {
        return $this->total - \count($this->entries);
    }
}
