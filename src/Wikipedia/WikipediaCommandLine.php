<?php

declare(strict_types=1);

namespace App\Wikipedia;

/**
 * A command line that starts with `wikipedia "Title"`: the
 * harness fetches the article and replaces that start with a `cat` of the file it wrote, the rest of the line runs as
 * typed in the jail (`wikipedia "Tour Eiffel" | grep -i hauteur`).
 *
 * Only the start of the line is read, never the rest: parsing bash (quotes, `$(…)`, `&&`) is a trap for a security
 * barrier. The title is one argument, `"…"` or `'…'` or a bare word, with no `$`, backquote nor backslash, followed by
 * the end of the line or an operator (`|`, `;`, `&`, `>`, a new line). Any other use of `wikipedia` (elsewhere in the
 * line, two words unquoted) reaches the jail as typed, where sandbox/bin/wikipedia explains how to call it.
 */
final readonly class WikipediaCommandLine
{
    public const string NAME = 'wikipedia';
    /** What sandbox/bin/wikipedia prints on stderr, replaced by how to call it in the turn's language (RunCommand). */
    public const string USAGE = '[harness:wikipedia-usage]';

    private const string PATTERN = <<<'REGEX'
        /\A[ \t]*wikipedia[ \t]+(?:"([^"$`\\\n]*)"|'([^'\n]*)'|([^\s"'|;&<>()$`\\]+))(?=[ \t]*(?:\z|[|;&>\n]))/u
        REGEX;

    private function __construct(
        /** The title or subject, as typed, trimmed. */
        public string $subject,
        /** What follows the argument, as typed: empty when the command is the call alone. */
        public string $rest,
    ) {
    }

    /** The call at the start of a command line, or null when the line does not start with one. */
    public static function parse(string $command): ?self
    {
        if (1 !== preg_match(self::PATTERN, $command, $match)) {
            return null;
        }
        $subject = trim($match[1].($match[2] ?? '').($match[3] ?? ''));

        return '' === $subject ? null : new self($subject, substr($command, \strlen($match[0])));
    }

    /** Whether the call is the whole command (nothing but blanks after the argument). */
    public function alone(): bool
    {
        return '' === trim($this->rest);
    }
}
