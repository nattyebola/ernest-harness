<?php

declare(strict_types=1);

namespace App\Map;

/**
 * The SVG of one map, written as MapRenderer draws: shapes reused by id, arrowheads per colour, names with a white halo,
 * a scale bar, the points above everything.
 */
final class SvgMap
{
    /** @var list<string> */
    private array $definitions = [];

    /** @var array<string, string> arrowhead id by colour */
    private array $arrowheads = [];

    private string $ground = '';
    private string $under = '';
    private string $body = '';
    private string $labels = '';
    private string $top = '';

    public function __construct(
        private readonly Viewport $viewport,
        private readonly string $font,
    ) {
    }

    /** A shape drawn more than once (a country: filled, then its border above the rivers). */
    public function define(string $d): string
    {
        $id = 's'.\count($this->definitions);
        $this->definitions[] = '<path id="'.$id.'" d="'.$d.'"/>';

        return $id;
    }

    /** The sea: drawn first. */
    public function ground(string $element): void
    {
        $this->ground .= $element;
    }

    /** Between the sea and the land: a highlighted sea, whose shape in the atlas runs over the coasts. */
    public function under(string $elements): void
    {
        $this->under .= $elements;
    }

    public function add(string $element): void
    {
        $this->body .= $element;
    }

    /** Drawn above the names: the numbered points. */
    public function top(string $elements): void
    {
        $this->top .= $elements;
    }

    public function arrowhead(string $color): string
    {
        if (!isset($this->arrowheads[$color])) {
            $id = 'a'.\count($this->arrowheads);
            $this->arrowheads[$color] = $id;
            $this->definitions[] = \sprintf(
                '<marker id="%s" viewBox="0 0 10 10" refX="7" refY="5" markerWidth="4" markerHeight="4" orient="auto-start-reverse"><path d="M0 0L10 5L0 10z" fill="%s"/></marker>',
                $id, $color,
            );
        }

        return $this->arrowheads[$color];
    }

    public function label(
        string $text,
        float $x,
        float $y,
        float $size,
        string $color,
        string $anchor = 'middle',
        bool $italic = false,
        float $spacing = 0.0,
        int $weight = 400,
    ): void {
        $this->labels .= \sprintf(
            '<text class="h" x="%s" y="%s" font-size="%s" fill="%s"%s%s%s%s>%s</text>',
            MapRenderer::n($x),
            MapRenderer::n($y),
            $size,
            $color,
            'middle' === $anchor ? ' text-anchor="middle"' : ('end' === $anchor ? ' text-anchor="end"' : ''),
            $italic ? ' font-style="italic"' : '',
            $spacing > 0 ? ' letter-spacing="'.$spacing.'"' : '',
            400 !== $weight ? ' font-weight="'.$weight.'"' : '',
            $this->escape($text),
        );
    }

    /**
     * A bar of a round number of kilometres in the bottom left corner, about a sixth of the width (Mercator only: on
     * a world map the scale changes across the image).
     */
    public function scaleBar(Labels $labels, string $locale): void
    {
        $perPixel = $this->viewport->kilometresPerPixel();
        if (null === $perPixel) {
            return;
        }
        $target = $perPixel * Viewport::WIDTH / 6;
        $magnitude = 10 ** floor(log10($target));
        $kilometres = $magnitude;
        foreach ([2, 5, 10] as $step) {
            if ($magnitude * $step <= $target) {
                $kilometres = $magnitude * $step;
            }
        }
        $length = $kilometres / $perPixel;
        $x = 14.0;
        $y = $this->viewport->height - 14.0;
        $number = new \NumberFormatter($locale, \NumberFormatter::DECIMAL)->format($kilometres);
        $text = (false === $number ? (string) $kilometres : $number).' km';

        $labels->reserve($x - 2, $y - 20, $x + max($length, mb_strlen($text) * 7) + 2, $y + 4);
        $this->body .= \sprintf(
            '<path d="M%1$s %2$sv4h%3$sv-4" fill="none" stroke="%4$s" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>',
            MapRenderer::n($x), MapRenderer::n($y - 4), MapRenderer::n($length), '#2f2a24',
        );
        $this->label($text, $x, $y - 8, 11.0, '#2f2a24', 'start');
    }

    public function finish(): string
    {
        return \sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %2$d" width="%1$d" height="%2$d" font-family="%3$s">'
            .'<style>.h{paint-order:stroke;stroke:#fff;stroke-width:3px;stroke-linejoin:round}</style>'
            .'<defs>%4$s</defs>%5$s<g>%6$s</g>%7$s</svg>',
            Viewport::WIDTH,
            $this->viewport->height,
            $this->escape($this->font),
            implode('', $this->definitions),
            $this->ground.$this->under.$this->body,
            $this->labels,
            $this->top,
        );
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
    }
}
