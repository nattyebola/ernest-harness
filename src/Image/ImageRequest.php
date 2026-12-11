<?php

declare(strict_types=1);

namespace App\Image;

/**
 * An ```image block as the model wrote it (docs/rendering.md): one key per line,
 * in English whatever the language, exactly one of `subject:` (a photo of that subject from Wikipedia) or `file:` (an
 * image of the workspace, its path as the model sees it), and an optional `caption:`.
 *
 *     subject: Eiffel Tower
 *     caption: Built for the 1889 World's Fair
 *
 * Anything else (an unknown key, a line without one, both forms or neither) makes the block unreadable: the page shows
 * its code, so the mistake is seen.
 */
final readonly class ImageRequest
{
    public const int MAX_BYTES = 2_048;

    /** A subject or a caption longer than this is not one. */
    public const int MAX_TEXT = 300;

    private function __construct(
        public ?string $subject,
        public ?string $file,
        public ?string $caption,
    ) {
    }

    public static function parse(string $code): ?self
    {
        if (\strlen($code) > self::MAX_BYTES) {
            return null;
        }

        $values = [];
        foreach (preg_split('/\r\n|\r|\n/', $code) ?: [] as $line) {
            // A list marker is tolerated: models like lists.
            $line = trim(preg_replace('/^\s*[-*]\s+/u', '', $line) ?? $line);
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^(subject|file|caption)\s*:\s*(.+)$/iu', $line, $match)) {
                return null;
            }
            $key = strtolower($match[1]);
            $value = trim(preg_replace('/\s+/u', ' ', $match[2]) ?? '');
            if (isset($values[$key]) || '' === $value || mb_strlen($value) > self::MAX_TEXT) {
                return null;
            }
            $values[$key] = $value;
        }

        $subject = $values['subject'] ?? null;
        $file = isset($values['file']) ? self::path($values['file']) : null;
        if ('' === $file || (null === $subject) === (null === $file)) {
            return null;
        }

        return new self($subject, $file, $values['caption'] ?? null);
    }

    /**
     * The path as the file manager reads it: relative to the workspace, as the model sees it from its working
     * directory (/work). Quotes and a leading "./" or "/work/" are what models add.
     */
    private static function path(string $path): string
    {
        $path = trim($path, " \t\"'`");

        return preg_replace('#^(?:/work/|\./)+#', '', $path) ?? $path;
    }
}
