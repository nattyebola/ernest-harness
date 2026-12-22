<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A Mermaid drawing leads nowhere: the model could otherwise put a link in it whose address is never shown (docs/security.md,
 * "Model output in the page"). Guards the source, the project having no JavaScript test runner: what Mermaid really
 * draws is checked in a browser (docs/technical-debt.md, U0).
 */
final class DiagramLinksTest extends TestCase
{
    private string $code;

    protected function setUp(): void
    {
        $source = new Filesystem()->readFile(__DIR__.'/../../assets/controllers/diagram_controller.js');
        // Comments name what the code does
        $this->code = (string) preg_replace(['~/\*.*?\*/~s', '~(?<![:\'"])//.*$~m'], '', $source);
    }

    public function testADrawingEntersThePageOnlyOnceItsLinksAreUndone(): void
    {
        preg_match_all('/(\w+)\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML|setHTMLUnsafe/', $this->code, $writes);

        self::assertSame(['parsed.innerHTML ='], $writes[0], 'Through insert(), for the bubble and the modal alike.');
        self::assertStringContainsString("parsed.content.querySelectorAll('a')", $this->code);
    }

    /**
     * Real run, Mermaid 13.0.0: a label's `[text](url)` is an `<a>` inside the `<text>`, where a `<g>` is not drawn
     * (the label came out empty).
     */
    public function testALinkInsideATextBecomesASpanAndStopsLookingLikeALink(): void
    {
        self::assertStringContainsString("link.closest('text') ? 'tspan' : 'g'", $this->code);
        self::assertStringContainsString("const LINK = ['href', 'target', 'rel', 'cursor', 'text-decoration'];", $this->code);
        self::assertStringContainsString('!LINK.includes(attribute.localName)', $this->code);
    }

    /**
     * Mermaid 13 draws labels as SVG text only, runs no callback and keeps its security keys out of the diagram's own
     * configuration: what would bring HTML labels, callbacks or images back is a plugin or an integrator option.
     */
    public function testNothingBringsHtmlLabelsCallbacksOrImagesBack(): void
    {
        self::assertStringContainsString("securityLevel: 'stricter'", $this->code, 'No absolute link nor image node (docs/security.md).');
        self::assertDoesNotMatchRegularExpression('/registerPlugins|registerExternalDiagrams|registerIconPacks|registerLayoutLoaders|imageLabels|linkSchemes/', $this->code);
    }
}
