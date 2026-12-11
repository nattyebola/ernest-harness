<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Figures written by the model as a fenced ```svg block: geometry and drawings Mermaid cannot make, with exact
 * coordinates (two parallel lines really are).
 *
 * Security: the SVG is shown as `<img src="data:image/svg+xml;base64,…">`, never inlined in the page nor served by the
 * harness: in an image, a browser runs no script and loads nothing from outside (no exfiltration through a URL, the
 * reason why ImagesAsLinksExtension turns Markdown images into links). The CSP already allows it (`img-src data:`).
 */
final readonly class FigureBlock implements ServerBlock
{
    public const string LANGUAGE = 'svg';

    /** Above this, no image: a drawing for a lesson is a few kilobytes. */
    public const int MAX_BYTES = 65_536;

    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        return [new TranslatableMessage('speech.figure')];
    }

    /**
     * The drawing's own proportions when its opening tag already gives them (a viewBox, else width and height, in
     * user units: a unit such as `mm` is ignored, the ratio stays right), else 4:3.
     */
    public function placeholder(string $code): Placeholder
    {
        $ratio = 4 / 3;
        if (1 === preg_match('/<svg\b[^>]*>/i', $code, $tag)) {
            $number = '([0-9]*\.?[0-9]+)';
            if (1 === preg_match('/\bviewBox\s*=\s*["\']\s*-?[0-9.]+[\s,]+-?[0-9.]+[\s,]+'.$number.'[\s,]+'.$number.'/i', $tag[0], $box)) {
                [, $width, $height] = $box;
            } elseif (1 === preg_match('/\swidth\s*=\s*["\']\s*'.$number.'/i', $tag[0], $w) && 1 === preg_match('/\sheight\s*=\s*["\']\s*'.$number.'/i', $tag[0], $h)) {
                [$width, $height] = [$w[1], $h[1]];
            }
            if (isset($width, $height) && (float) $width > 0 && (float) $height > 0) {
                $ratio = (float) $width / (float) $height;
            }
        }

        return new Placeholder(new TranslatableMessage('chat.pending.figure'), $ratio, maxWidth: '30rem');
    }

    /**
     * Always a figure: one the browser could not draw (too big, not XML, another root) is still cut out, its code shown
     * under a note. Models often leave out the namespace, without which an image shows nothing: it is added.
     */
    public function read(string $code): Figure
    {
        $code = trim($code);
        if ('' === $code || \strlen($code) > self::MAX_BYTES) {
            return new Figure();
        }

        $document = $this->parse($code);
        $root = $document?->documentElement;
        if (!$root instanceof \Dom\Element || 'svg' !== $root->localName) {
            return new Figure();
        }
        if (self::SVG_NAMESPACE !== $root->namespaceURI) {
            // Added on the source, so that every element of the drawing is in the namespace, not the root alone.
            $document = $this->parse(preg_replace('/<svg\b/', '<svg xmlns="'.self::SVG_NAMESPACE.'"', $code, 1) ?? $code);
            $root = $document?->documentElement;
            if (!$root instanceof \Dom\Element || self::SVG_NAMESPACE !== $root->namespaceURI) {
                return new Figure();
            }
        }

        $xml = $document->saveXml($root);
        if (false === $xml) {
            return new Figure();
        }

        $title = null;
        foreach ($root->children as $child) {
            if ('title' === $child->localName) {
                $title = trim(preg_replace('/\s+/u', ' ', $child->textContent ?? '') ?? '');
                break;
            }
        }

        return new Figure('data:image/svg+xml;base64,'.base64_encode($xml), '' === $title ? null : $title);
    }

    /** An image on white like a sheet of paper, "Show the code" under it. */
    public function template(): string
    {
        return 'chat/_figure.html.twig';
    }

    /**
     * The block read as XML: no network (LIBXML_NONET), no entity substituted (no LIBXML_NOENT), libxml's own limits
     * against entity expansion; null when it is not well-formed.
     */
    private function parse(string $code): ?\Dom\XMLDocument
    {
        try {
            return \Dom\XMLDocument::createFromString($code, \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING);
        } catch (\Exception|\ValueError) {
            return null;
        }
    }
}
