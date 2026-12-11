/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import katex from 'katex';
import { failed } from '../answer/pending.js';

/*
 * Renders the ```math blocks of a final answer (docs/rendering.md, "Maths"): the server shows
 * each one as code (`pre[data-lang="math"]`, App\Markdown\Block\FormulaBlock), this controller replaces it with the formula.
 * No delimiter is looked for in the text: dollars, \( and \[ are plain text.
 *
 * Lazy (stimulusFetch): KaTeX is only downloaded on a page that shows a formula; the templates put this controller
 * only on a final text that holds a ```math block (drawn_in_browser(), App\Twig\AnswerBlocksExtension).
 * MathML output: the browser draws the formula itself, with no KaTeX font or CSS to serve.
 * A formula KaTeX cannot read keeps its skeleton, which says so, its code under "Show the code" (no
 * jump); nested in a list, it stays the code it is. No error to hover over.
 * trust stays false (default): no \href nor HTML injected from a formula. maxSize and maxExpand cap what a formula may
 * ask for (\rule{5000em}{5000em}, macros expanding without end): the text comes from the model.
 */
export default class extends Controller {
    connect() {
        for (const source of this.element.querySelectorAll('pre[data-lang="math"]')) {
            // A top-level block waits in a skeleton (chat/_pending_block.html.twig): the formula takes its place; one
            // KaTeX cannot read leaves the skeleton, which says so (its code under "Show the code")
            const slot = source.closest('[data-answer-pending]') ?? source;
            const block = document.createElement('div');
            block.className = 'math-block';
            try {
                katex.render(source.textContent, block, {
                    displayMode: true,
                    output: 'mathml',
                    throwOnError: true,
                    maxSize: 20,
                    maxExpand: 100,
                });
            } catch {
                if (slot !== source) {
                    failed(slot);
                }
                continue;
            }
            slot.replaceWith(block);
        }
    }
}
