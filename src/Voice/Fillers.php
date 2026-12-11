<?php

declare(strict_types=1);

namespace App\Voice;

use function Symfony\Component\String\u;

/**
 * Removes hesitations from a transcribed question (the "heuuu" go away): the
 * interjections that are never a word of a question, in French and English, with the comma or ellipsis that follows
 * them. Prudent on purpose: "bah", "ben", "like", "genre" may be words, they stay.
 */
final class Fillers
{
    // euh, euuuh, heu, heuuu, hum, hmm, mmh, uh, uhm, um, umm, erm (any repeated letter), whole words only.
    private const string FILLER = '(?:e+u+h+|h+e+u+h*|h+u+m+|h+m+|m+h+|u+h+m*|u+m+|e+r+m+)';

    public static function strip(string $text): string
    {
        $stripped = preg_replace('/(?<![\p{L}\p{N}])'.self::FILLER.'(?![\p{L}\p{N}])\s*(?:\.{3}|…|,)?/iu', '', $text) ?? $text;
        // Spaces left behind, a space before a comma or a full stop (never before "?", "!", ";", ":", spaced in
        // French), then a text that now starts with a punctuation mark.
        $stripped = preg_replace(['/[ \t]{2,}/u', '/[ \t]+([,.])/u', '/^[\s,.…]+/u'], [' ', '$1', ''], $stripped) ?? $stripped;
        $stripped = trim($stripped);

        // A first letter made lowercase by the hesitation before it: "Euh, quelle heure" → "Quelle heure".
        return '' === $stripped || $stripped === trim($text) ? $stripped : u($stripped)->title()->toString();
    }
}
