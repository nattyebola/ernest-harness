// Puts the keyboard focus back where it belongs when a Live re-render or a Turbo visit took it away (WCAG 2.4.3).
// Driven by attributes set in the templates; never takes the focus from where the user put it: only
// when it was inside the component when the action started and is lost after it (on <body>).
//
// - data-focus-after-render="<id> [<id>…]", on a control or on a container of controls (a form): the focus was on it
//   and the re-render removed it (Stop once the turn stops, Save/Cancel of a form that closes) → the first of these
//   ids still in the component. On the #latest anchor too: a Turbo visit to it (a conversation link, the first
//   message's redirect) focuses that empty span at the end of the page, which is no place to type from.
// - data-focus-invalid, on a component's root: after a refused action (HTTP 422, a form's errors), the focus goes to
//   its first field with aria-invalid="true" that is shown (not in a tab not selected), where its error is read
//   (Modern Web Guidance, forms: "move focus to the first invalid field").
//
// "Lost" also covers two traps: Live's morphing reuses nodes by position, so the node that kept the focus may now be
// another control (once Stop is gone, its node becomes the send button, still focused); and Chrome takes the focus
// off a button that becomes disabled (data-loading="addAttribute(disabled)", during its own action). Never "the same
// node again" for that reason: it may no longer be the same control.
//
// No built-in way: Live keeps the focus only on a node its morphing keeps, and Turbo focuses an anchor it scrolls to.
const watched = new WeakSet();

document.addEventListener('live:connect', (event) => {
    const component = event.detail.component;
    // A component reconnects (Turbo's cache, Back): its hooks are already there.
    if (watched.has(component)) {
        return;
    }
    watched.add(component);

    let pending = null;
    // Before the loading state: it disables the button being pressed, which loses the focus.
    component.on('request:started', () => {
        const focused = document.activeElement;
        const root = component.element;
        if (!focused || focused === document.body || !root.contains(focused)) {
            pending = null;

            return;
        }
        const declaring = focused.closest('[data-focus-after-render]');
        pending = declaring && root.contains(declaring)
            ? { element: focused, declaring, targets: declaring.dataset.focusAfterRender, refused: false }
            : { element: focused, declaring: null, targets: null, refused: false };
    });
    component.on('render:started', (html, response) => {
        if (pending) {
            pending.refused = 422 === response.response.status;
        }
    });
    component.on('render:finished', () => {
        const state = pending;
        pending = null;
        if (!state) {
            return;
        }
        // After the controllers the re-render brought have connected: an autofocus field (submit-shortcut) takes the
        // focus itself.
        setTimeout(() => restore(component.element, state));
    });
});

// Turbo focused the anchor of the visit (Turbo 8: View#scrollToAnchor) then removed its tabindex. The browser moves
// the focus off the span only at its next rendering update ("focus fixup"), which may come after turbo:load: the focus
// is then still on the anchor here, and counts as lost too (the owner saw it after Ctrl+Enter from /).
document.addEventListener('turbo:load', () => {
    const anchor = window.location.hash.length > 1 ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null;
    if (!lost() && document.activeElement !== anchor) {
        return;
    }
    const target = anchor ? firstOf(anchor.dataset.focusAfterRender, document) : null;
    // The page stays where the anchor put it (the composer is docked, always in view).
    target?.focus({ preventScroll: true });
});

function restore(root, state) {
    if (!root.isConnected) {
        return;
    }
    // Refused: to the first error even from a field that kept the focus (Enter in a valid field), never from outside.
    if (state.refused && root.hasAttribute('data-focus-invalid') && (lost() || root.contains(document.activeElement))) {
        // The first one shown: another may be in a tab not selected (SystemPromptForm's languages), where it cannot
        // take the focus. getClientRects(): checkVisibility() is not Baseline Widely available yet.
        const fields = [...root.querySelectorAll('[aria-invalid="true"]')];
        const field = fields.find((candidate) => candidate.getClientRects().length > 0) ?? fields[0];
        if (field) {
            field.focus();

            return;
        }
    }
    // What declared the targets is gone: removed, or its node reused by the morphing for another control, which then
    // still holds the focus (once Stop is gone, its node becomes the send button).
    const declaring = state.declaring;
    const gone = declaring && (!declaring.isConnected || declaring.dataset.focusAfterRender !== state.targets);
    if (lost() || (gone && document.activeElement === state.element)) {
        firstOf(state.targets, root)?.focus();
    }
}

/** The first focusable element of a list of ids, inside root. */
function firstOf(ids, root) {
    for (const id of (ids ?? '').split(/\s+/).filter(Boolean)) {
        const element = document.getElementById(id);
        if (element && root.contains(element) && focusable(element)) {
            return element;
        }
    }

    return null;
}

function lost() {
    const active = document.activeElement;

    return !active || active === document.body;
}

function focusable(element) {
    return !element.disabled && !element.closest('[inert], [hidden]');
}
