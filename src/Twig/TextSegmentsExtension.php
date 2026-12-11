<?php

declare(strict_types=1);

namespace App\Twig;

use App\Markdown\TextSegment;
use App\Markdown\TextSegments;
use Twig\Attribute\AsTwigFunction;

/**
 * An answer cut around its blocks (chat/_segments.html.twig, ChoicesForm): in a final answer, a ```svg block as an
 * image, a ```choices block as a form; while it is written, every block as a skeleton (TextSegments::whileWriting()).
 */
final readonly class TextSegmentsExtension
{
    public function __construct(private TextSegments $segments)
    {
    }

    /**
     * @return list<TextSegment>
     */
    #[AsTwigFunction('text_segments')]
    public function segments(string $text): array
    {
        return $this->segments->of($text);
    }

    /**
     * @return list<TextSegment>
     */
    #[AsTwigFunction('writing_segments')]
    public function whileWriting(string $text): array
    {
        return $this->segments->whileWriting($text);
    }

    /**
     * Whether a final text asks the user something the page answers with a form (ChoicesForm).
     */
    #[AsTwigFunction('has_choices')]
    public function hasChoices(?string $text): bool
    {
        return null !== $text && $this->segments->apply($text) && [] !== $this->segments->questions($text);
    }
}
