import { Controller } from '@hotwired/stimulus';

/*
 * Escape anywhere on the page clicks the composer's Stop button, which only exists while a turn runs.
 * Not when Escape closes something else first, or a field handled the key itself. Bootstrap's own Escape handler
 * runs before this one (on the element, this one on window): a modal has already lost .show by then, but <body> keeps
 * .modal-open, and the dialog its aria-modal, until the end of its transition; a drawer (any offcanvas, offcanvas-xl
 * included) keeps .show and aria-modal while it closes; a dropdown menu still has .show.
 * Usage: <button data-controller="stop-shortcut" data-action="keydown@window->stop-shortcut#stop …">
 */
const OPEN_OVERLAY = 'body.modal-open, [aria-modal="true"], .offcanvas.show, .offcanvas.showing, .modal.show, .dropdown-menu.show';

export default class extends Controller {
    stop(event) {
        if (event.key !== 'Escape' || event.isComposing || event.defaultPrevented || this.element.disabled) {
            return;
        }
        if (document.querySelector(OPEN_OVERLAY)) {
            return;
        }
        event.preventDefault();
        this.element.click();
    }
}
