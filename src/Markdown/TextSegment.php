<?php

declare(strict_types=1);

namespace App\Markdown;

use App\Markdown\Block\AnswerBlock;
use App\Markdown\Block\ChoicesBlock;
use App\Markdown\Block\Placeholder;

/**
 * A piece of an answer's text (TextSegments): Markdown rendered as such, a block the server shows, or a block still
 * pending (written, or waiting for the browser to draw it) shown as a skeleton.
 */
final readonly class TextSegment
{
    /**
     * @param string           $text    Markdown: its source; a block: its code as written (its "Show the code")
     * @param AnswerBlock|null $type    the block's type, null for Markdown
     * @param object|null      $block   what the type read of the block (ServerBlock::read()), null while pending
     * @param int              $number  the block's rank among the text's blocks of its type, from 0
     * @param Placeholder|null $pending the skeleton shown instead of the block (chat/_pending_block.html.twig)
     */
    public function __construct(
        public string $text,
        public ?AnswerBlock $type = null,
        public ?object $block = null,
        public int $number = 0,
        public ?Placeholder $pending = null,
    ) {
    }

    /** A question the user answers (ChoicesForm), written or still pending. */
    public function isQuestion(): bool
    {
        return $this->type instanceof ChoicesBlock;
    }
}
