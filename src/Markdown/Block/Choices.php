<?php

declare(strict_types=1);

namespace App\Markdown\Block;

/**
 * The answers the model offers to a question, written as a fenced ```choices block (ChoicesBlock) after the question:
 * a clarifying question as in Claude Code, or a quiz. The question itself is the Markdown before the block (formulas,
 * diagrams, figures), never inside it.
 *
 *     - Yes             one answer (radio buttons, or a button each for a lone question)
 *     [ ] 4             several answers (check boxes); "- [ ]" and "[x]" too
 *     ...               the user may also type an answer of their own ("…", "- ..." too); alone: a free answer only
 *
 * Options are plain text (Unicode maths: x², √2). A block with any other line, too many options or none at all is
 * not a choices block: it stays the code it is, so a mistake of the model is seen, never half-understood.
 */
final readonly class Choices
{
    public const int MAX_OPTIONS = 12;

    public const int MAX_OPTION_LENGTH = 300;

    /**
     * @param list<string> $options  in the order written
     * @param bool         $multiple check boxes (several answers) rather than radio buttons
     * @param bool         $free     a field for an answer of the user's own
     */
    public function __construct(
        public array $options,
        public bool $multiple,
        public bool $free,
    ) {
    }

    /**
     * The block's choices, or null when it is not a choices block the page can show (see the class).
     */
    public static function parse(string $code): ?self
    {
        $options = [];
        $multiple = false;
        $free = false;
        foreach (preg_split('/\R/u', $code) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            // The free answer, also written as an option ("- ...", seen in a real answer)
            if (1 === preg_match('/^(?:(?:[-*+]|\d{1,2}[.)])\s+)?(?:\[[ xX]?\]\s*)?(?:\.{3}|…)$/u', $line)) {
                $free = true;
            } elseif (1 === preg_match('/^(?:(?:[-*+]|\d{1,2}[.)])\s+)?\[[ xX]?\]\s*(.+)$/u', $line, $match)) {
                $multiple = true;
                $options[] = $match[1];
            } elseif (1 === preg_match('/^(?:[-*+]|\d{1,2}[.)])\s+(.+)$/u', $line, $match)) {
                $options[] = $match[1];
            } else {
                return null;
            }
        }

        $options = array_map(trim(...), $options);
        $tooLong = array_any($options, static fn (string $option): bool => mb_strlen($option) > self::MAX_OPTION_LENGTH);
        if ($tooLong || \count($options) > self::MAX_OPTIONS || ([] === $options && !$free)) {
            return null;
        }

        return new self($options, $multiple, $free);
    }

    /** A lone choice per click: no box to tick, no free answer. */
    public function isSingle(): bool
    {
        return !$this->multiple && !$this->free;
    }
}
