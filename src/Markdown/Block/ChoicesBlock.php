<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The answers the model offers to a question, written as a fenced ```choices block after the question (the format:
 * Choices). Shown as a form by ChoicesForm, which
 * also sends the answers.
 */
final readonly class ChoicesBlock implements ServerBlock
{
    public const string LANGUAGE = 'choices';

    public function language(): string
    {
        return self::LANGUAGE;
    }

    /**
     * Its answers, said as one sentence, so that a child who reads little hears what to choose; a free answer only, or
     * a block the page shows as code, says nothing more.
     */
    public function spoken(string $code): array
    {
        $choices = Choices::parse($code);

        return !$choices instanceof Choices || [] === $choices->options
            ? []
            : [new TranslatableMessage('speech.choices', ['options' => implode(', ', $choices->options)])];
    }

    /** One line per answer written so far (each a row of the form), at least one. */
    public function placeholder(string $code): Placeholder
    {
        $answers = preg_match_all('/^[ \t]*\S/m', $code);

        return new Placeholder(new TranslatableMessage('chat.pending.choices'), lines: max(1, (int) $answers));
    }

    public function read(string $code): ?Choices
    {
        return Choices::parse($code);
    }

    /** Inside ChoicesForm, a group of radio buttons or check boxes; elsewhere, the block as written. */
    public function template(): string
    {
        return 'chat/_choices.html.twig';
    }
}
