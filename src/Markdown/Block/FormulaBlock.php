<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Formulas written by the model as a fenced ```math block (docs/rendering.md):
 * Unicode first (12 × 7 = 84, x², √2), LaTeX only when Unicode is not enough, and only in such a block, never
 * inline nor between dollars. Inside code, Markdown never touches the LaTeX and a lone "$" stays an amount.
 * Rendered in the browser by KaTeX (math_controller.js).
 */
final readonly class FormulaBlock implements BrowserBlock
{
    public const string LANGUAGE = 'math';

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        return [new TranslatableMessage('speech.formula')];
    }

    /** A formula in display mode: about one tall line. */
    public function placeholder(string $code): Placeholder
    {
        return new Placeholder(new TranslatableMessage('chat.pending.formula'), lines: 1);
    }

    public function controller(): string
    {
        return 'math';
    }

    /** KaTeX comes through the import map. */
    public function assets(): array
    {
        return [];
    }

    public function template(): ?string
    {
        return null;
    }

    /** KaTeX is quick: a re-render replaces the text and the controller runs again. */
    public function slow(): bool
    {
        return false;
    }
}
