<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A fenced block the model writes in an answer and the page shows as something other than code: a diagram, a formula,
 * a figure, questions. A block is text, never a tool; one the page cannot show
 * stays the code it is, so a mistake of the model is seen, never half-understood.
 *
 * Two kinds, both shown only in a final bubble:
 * - BrowserBlock: the server leaves the code (`<pre data-lang>`), a Stimulus controller draws it;
 * - ServerBlock: TextSegments cuts it out of the answer, its own template shows it.
 * While it is written (and a BrowserBlock until it is drawn), a block is a skeleton of about its size, its code under
 * "Show the code" (placeholder(), TextSegments::whileWriting()).
 *
 * Every implementation is found by its tag (AnswerBlocks): a new block is one class, its template or controller, a
 * line of the system prompt and its translations.
 */
#[AutoconfigureTag(self::TAG)]
interface AnswerBlock
{
    public const string TAG = 'app.answer_block';

    /** The info string of the block (```mermaid), lower case: one word, as CommonMark and tempest read it. */
    public function language(): string;

    /**
     * What a listener hears instead of the block (SpokenText): sentences, none to say nothing.
     *
     * @return list<TranslatableInterface>
     */
    public function spoken(string $code): array;

    /**
     * The room the block keeps while it is written, from its code so far (possibly cut anywhere): about the size of
     * what will be shown.
     */
    public function placeholder(string $code): Placeholder;
}
