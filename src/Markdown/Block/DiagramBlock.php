<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Diagrams written by the model as a fenced ```mermaid block (Mermaid only, drawn in the browser by
 * diagram_controller.js).
 */
final readonly class DiagramBlock implements BrowserBlock
{
    public const string LANGUAGE = 'mermaid';

    /**
     * Mermaid's own single-file build, copied by hand from the npm package (debt U0): the
     * controller loads it as a classic script. Upgrading: a new directory, this path, the debt entry's checks.
     */
    public const string LIBRARY = 'lib/mermaid-12.4.1/mermaid.min.js';

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        return [new TranslatableMessage('speech.diagram')];
    }

    /**
     * A diagram's size depends on its nodes, known only once drawn; its first line says its shape (real runs:
     * an 8-step `flowchart TD` was 286 × 553 px at 375 px, where 16:9 kept 161 px; a 4-step
     * `flowchart LR` 457 × 53 px at 1280 px, where 16:9 kept 257 px). Mermaid never draws
     * one wider than its own size: a narrow shape is capped, or it would be far too tall on a wide screen.
     */
    public function placeholder(string $code): Placeholder
    {
        $label = new TranslatableMessage('chat.pending.diagram');
        $header = preg_match('/^\s*(\w+)(?:[ \t]+(\w+))?/', $code, $match) ? [strtolower($match[1]), strtoupper($match[2] ?? '')] : ['', ''];

        return match (true) {
            // A row of nodes: as tall as a few lines whatever the width (4 seasons, `flowchart LR`: 457 × 53 px)
            \in_array($header[0], ['flowchart', 'graph'], true) && \in_array($header[1], ['LR', 'RL'], true) => new Placeholder($label, lines: 3),
            \in_array($header[0], ['flowchart', 'graph', 'statediagram', 'mindmap'], true) => new Placeholder($label, 3 / 5, maxWidth: '20rem'),
            'sequencediagram' === $header[0] => new Placeholder($label, 1.0, maxWidth: '30rem'),
            'pie' === $header[0] => new Placeholder($label, 4 / 3, maxWidth: '30rem'),
            default => new Placeholder($label, 4 / 3),
        };
    }

    public function controller(): string
    {
        return 'diagram';
    }

    public function assets(): array
    {
        return ['library' => self::LIBRARY];
    }

    /** What the controller builds around each diagram ("Enlarge", "Show the code"), translated. */
    public function template(): string
    {
        return 'chat/_diagram.html.twig';
    }

    /** Mermaid is loaded lazily and draws slowly; the thread re-renders at the end of every turn. */
    public function slow(): bool
    {
        return true;
    }
}
