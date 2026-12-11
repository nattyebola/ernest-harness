<?php

declare(strict_types=1);

namespace App\Markdown\Block;

/**
 * A block shown by the server: TextSegments cuts it out of a final answer (top level and closed only), and its
 * template shows what read() made of it (chat/_segments.html.twig).
 */
interface ServerBlock extends AnswerBlock
{
    /** What the template shows, or null when the block stays code in the Markdown. */
    public function read(string $code): ?object;

    /**
     * The template showing the block, given `segment` (its TextSegment) and `id` (unique on the page, for its parts).
     */
    public function template(): string;
}
