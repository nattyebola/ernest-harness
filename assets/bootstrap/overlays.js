// Bootstrap drawers (offcanvas) and dialogs (modal) never travel to another page nor into Turbo's cache.
//
// A tap on a conversation in the drawer navigates without closing it. Turbo would cache the page as it is (drawer
// .show, backdrop, <body> overflow: hidden) and Back would restore it from the cache with no Bootstrap instance
// behind it: the cross, the backdrop and Escape would do nothing, the page would not scroll, and the drawer left open
// would keep Escape from stopping a turn.
import { Modal, Offcanvas } from 'bootstrap';

const OFFCANVAS = '.offcanvas, .offcanvas-sm, .offcanvas-md, .offcanvas-lg, .offcanvas-xl, .offcanvas-xxl';

// Another page (a link, a form, Back and Forward: only turbo:visit is fired for all of them): close what is open the
// Bootstrap way, which also releases its focus trap and its Escape handler.
document.addEventListener('turbo:visit', () => {
    for (const element of document.querySelectorAll(OFFCANVAS)) {
        if (element.matches('.show, .showing')) {
            Offcanvas.getInstance(element)?.hide();
        }
    }
    for (const element of document.querySelectorAll('.modal.show')) {
        Modal.getInstance(element)?.hide();
    }
});

// The snapshot is taken right after this event, possibly before the closing transitions above have ended (a
// prefetched page shows at once): what is left of them is removed from the page that leaves, so the cached copy is
// the page at rest.
document.addEventListener('turbo:before-cache', () => {
    let leftovers = false;
    for (const element of document.querySelectorAll(OFFCANVAS)) {
        leftovers = clean(element, ['show', 'showing', 'hiding']) || leftovers;
    }
    for (const element of document.querySelectorAll('.modal')) {
        if (clean(element, ['show'])) {
            element.style.removeProperty('display');
            element.setAttribute('aria-hidden', 'true');
            leftovers = true;
        }
    }
    for (const backdrop of document.querySelectorAll('.offcanvas-backdrop, .modal-backdrop')) {
        backdrop.remove();
        leftovers = true;
    }
    if (leftovers || document.body.classList.contains('modal-open')) {
        // What Bootstrap's scrollbar helper put on <body> while a drawer or a dialog was open.
        document.body.classList.remove('modal-open');
        for (const property of ['overflow', 'padding-right']) {
            const saved = document.body.getAttribute(`data-bs-${property}`);
            document.body.removeAttribute(`data-bs-${property}`);
            if (null === saved) {
                document.body.style.removeProperty(property);
            } else {
                document.body.style.setProperty(property, saved);
            }
        }
    }
});

/** Takes an open drawer's or dialog's state off it; true if it was open. */
function clean(element, classes) {
    const open = classes.some((name) => element.classList.contains(name)) || element.hasAttribute('aria-modal');
    if (open) {
        element.classList.remove(...classes);
        element.removeAttribute('aria-modal');
        element.removeAttribute('role');
    }

    return open;
}
