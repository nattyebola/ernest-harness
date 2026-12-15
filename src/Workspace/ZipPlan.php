<?php

declare(strict_types=1);

namespace App\Workspace;

use ZipStream\ZipStream;

/**
 * A zip checked before its first byte (size, content): streamed to the browser while it is built, so nothing is written
 * on the server's disk; past the first byte, an error can no longer change the HTTP status.
 */
final readonly class ZipPlan
{
    /** $place of a shelf of the library. */
    public const string LIBRARY = 'library';

    /**
     * @param ?string                                  $name    the folder's name, null for a whole place
     * @param string                                   $place   the place it is in: "" (the account's files), "scratch" or "library"
     * @param list<array{name: string, file: ?string}> $entries path in the archive, and the file on disk (null: a directory)
     */
    public function __construct(
        public ?string $name,
        public string $place,
        public array $entries,
        public int $bytes,
    ) {
    }

    /**
     * Writes the archive to the output (php://output, inside a StreamedResponse). Each file is opened when its turn
     * comes, following a link swapped in since the listing.
     */
    public function stream(): void
    {
        $zip = new ZipStream(sendHttpHeaders: false, flushOutput: true);
        foreach ($this->entries as $entry) {
            if (null === $entry['file']) {
                $zip->addDirectory($entry['name']);
            } else {
                $zip->addFileFromPath($entry['name'], $entry['file']);
            }
        }
        $zip->finish();
    }
}
