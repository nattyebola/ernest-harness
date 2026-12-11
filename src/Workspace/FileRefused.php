<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * A file action of the user that was refused: an upload, or keeping, renaming or deleting a file of the "Files"
 * panel. The message is a translation key (domain "messages").
 */
final class FileRefused extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(
        string $translationKey,
        public readonly array $parameters = [],
    ) {
        parent::__construct($translationKey);
    }
}
