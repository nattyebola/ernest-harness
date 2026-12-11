<?php

declare(strict_types=1);

namespace App\Markdown\Block;

/**
 * A block drawn by the browser: the server renders it as code (HighlightedCodeBlockRenderer, `<pre data-lang>`, plain
 * text), and a final bubble holding one gets its Stimulus controller (chat/_part.html.twig, ChoicesForm), which finds
 * it by that `data-lang` and draws it.
 */
interface BrowserBlock extends AnswerBlock
{
    /** The Stimulus controller that draws the blocks (`diagram`: diagram_controller.js). */
    public function controller(): string;

    /**
     * The controller's values that are assets, by value name, given to it as their public URL (asset()).
     *
     * @return array<string, string>
     */
    public function assets(): array;

    /** A template the controller needs inside its element (the parts it builds, translated), or null. */
    public function template(): ?string;

    /**
     * Whether drawing takes a while: Live then never touches the drawn answer again (data-live-ignore, matched by the
     * message's id) instead of replacing it whole at a re-render (data-skip-morph: the controller runs again).
     */
    public function slow(): bool;
}
