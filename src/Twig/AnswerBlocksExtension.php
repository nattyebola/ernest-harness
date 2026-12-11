<?php

declare(strict_types=1);

namespace App\Twig;

use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\BrowserBlock;
use Symfony\Component\Asset\Packages;
use Symfony\UX\StimulusBundle\Dto\StimulusAttributes;
use Symfony\UX\StimulusBundle\Helper\StimulusHelper;
use Twig\Attribute\AsTwigFunction;

/**
 * The blocks of a final answer the browser draws (BrowserBlock, chat/_part.html.twig, ChoicesForm): only such a text
 * gets their controllers (and their libraries, loaded lazily).
 */
final readonly class AnswerBlocksExtension
{
    public function __construct(
        private AnswerBlocks $blocks,
        private StimulusHelper $stimulus,
        private Packages $packages,
    ) {
    }

    /**
     * @return list<BrowserBlock>
     */
    #[AsTwigFunction('drawn_in_browser')]
    public function drawnInBrowser(?string $text): array
    {
        return $this->blocks->drawnInBrowser($text);
    }

    /**
     * The element's controllers and their values (`data-controller="diagram math" data-diagram-library-value="…"`).
     *
     * @param list<BrowserBlock> $blocks
     */
    #[AsTwigFunction('drawing_attributes', isSafe: ['html_attr'])]
    public function drawingAttributes(array $blocks): StimulusAttributes
    {
        $attributes = $this->stimulus->createStimulusAttributes();
        foreach ($blocks as $block) {
            $attributes->addController($block->controller(), array_map($this->packages->getUrl(...), $block->assets()));
        }

        return $attributes;
    }
}
