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

    public function testTheDiagramCannotAllowLinksAndFormsInItsLabels(): void
    {
        self::assertMatchesRegularExpression("/FORBID_TAGS: \\[[^\\]]*'a'[^\\]]*'form'/", $this->code);
        self::assertStringContainsString("securityLevel: 'strict'", $this->code);
        self::assertStringContainsString('dompurifyConfig: LABELS', $this->code);
        self::assertStringContainsString("secure: ['dompurifyConfig']", $this->code);
    }
}
