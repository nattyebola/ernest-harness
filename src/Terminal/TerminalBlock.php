<?php

declare(strict_types=1);

namespace App\Terminal;

/**
 * The first command block of a model's text: ```shell … ```. Only that language runs: a ```bash or ```sh block is an
 * example shown to the user, like a ```text block or a block with no language, so an example written in ```bash for
 * the user is never run.
 */
final readonly class TerminalBlock
{
    private const string PATTERN = '/^```[ \t]*shell[ \t]*\n(.*?)\n?^```[ \t]*$/ms';

    private function __construct(
        /** The command as typed, without the fences. */
        public string $command,
        /** Byte offset of the opening fence. */
        public int $start,
        /** Byte offset just after the closing fence: whatever the model wrote past it is not part of its turn. */
        public int $end,
    ) {
    }

    public static function find(string $text): ?self
    {
        if (1 !== preg_match(self::PATTERN, $text, $match, \PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $command = $match[1][0];
        if ('' === trim($command)) {
            return null;
        }

        return new self($command, $match[0][1], $match[0][1] + \strlen($match[0][0]));
    }
}
