<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * A file or a directory shown by the file manager.
 *
 * $path is the path the model uses too: "scratch/…" for the work directory, relative to the account's root otherwise.
 * It is also what the download route and the actions receive.
 */
final readonly class WorkspaceEntry
{
    /** Bootstrap Icons per kind of file (imported in assets/icons/bi/), guessed from the name: a hint for the eye. */
    private const array ICONS = [
        'bi:file-earmark-image' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp', 'heic', 'tif', 'tiff'],
        'bi:file-earmark-pdf' => ['pdf'],
        'bi:file-earmark-text' => ['txt', 'md', 'rtf', 'odt', 'doc', 'docx', 'log'],
        'bi:file-earmark-spreadsheet' => ['csv', 'ods', 'xls', 'xlsx', 'tsv'],
        'bi:file-earmark-zip' => ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar'],
        'bi:file-earmark-code' => ['py', 'php', 'js', 'ts', 'sh', 'html', 'css', 'json', 'xml', 'yaml', 'yml', 'sql', 'c', 'h', 'java', 'rs', 'go'],
        'bi:file-earmark-music' => ['mp3', 'ogg', 'wav', 'flac', 'm4a', 'opus', 'webm'],
        'bi:file-earmark-play' => ['mp4', 'mkv', 'mov', 'avi'],
    ];

    public function __construct(
        public string $path,
        public bool $directory,
        public int $size,
        public int $modifiedAt,
    ) {
    }

    public function name(): string
    {
        return basename($this->path);
    }

    public function icon(): string
    {
        if ($this->directory) {
            return 'bi:folder-fill';
        }
        $extension = strtolower(pathinfo($this->path, \PATHINFO_EXTENSION));
        foreach (self::ICONS as $icon => $extensions) {
            if (\in_array($extension, $extensions, true)) {
                return $icon;
            }
        }

        return 'bi:file-earmark';
    }

    /**
     * Named like an image the manager can preview: only a hint for the template, the preview route reads the content
     * (WorkspaceFiles::resolvePreview()).
     */
    public function looksLikeImage(): bool
    {
        return !$this->directory && 1 === preg_match('/\.(png|jpe?g|gif|webp)$/i', $this->path);
    }

    /**
     * Stable part of the HTML ids of the entry's controls (menu, rename, delete): Live keeps the focus on them across
     * re-renders, and an opened preview stays open.
     */
    public function key(): string
    {
        return hash('xxh3', $this->path);
    }
}
