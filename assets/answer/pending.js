/*
 * A block waiting in its skeleton (chat/_pending_block.html.twig, [data-answer-pending]) that its controller could not
 * draw (diagram_controller.js, math_controller.js): the skeleton keeps its room, so nothing below it moves, stops
 * glowing and says the block could not be drawn; its code stays under "Show the code".
 * Calling it again on the same block changes nothing.
 */
export function failed(slot) {
    slot.removeAttribute('aria-busy');
    slot.querySelector(':scope > progress')?.remove();
    slot.classList.add('answer-pending-failed');
    const message = slot.querySelector('[data-answer-pending-failure]');
    if (message) {
        message.hidden = false;
    }
}
