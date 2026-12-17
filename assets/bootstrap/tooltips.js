// Bootstrap tooltips for every [data-bs-toggle="tooltip"][data-bs-title], never the browser's title attribute,
// which no theme reaches (everything through Bootstrap).
//
// One delegated instance on <html>, which outlives Turbo visits and Live re-renders: each element gets its own
// instance on its first hover or focus. Only where the device can hover: a phone never showed a title either, and a
// tap would leave a tooltip standing over the page. A tooltip is never the only way to learn something: the
// element keeps its text or aria-label.
//
// Exception: an element marked data-tooltip-tap (the conversation header's model chip) shows
// its tooltip on a tap where the device cannot hover; a tap elsewhere, or TAP_DELAY, hides it.
import { Tooltip } from 'bootstrap';

const SELECTOR = '[data-bs-toggle="tooltip"]';
const TAP_SELECTOR = '[data-bs-toggle="tooltip"][data-tooltip-tap]';
const TAP_DELAY = 4000; // ms a tapped tooltip stays

/** Elements whose tooltip is on screen, with the id of that tooltip (their aria-describedby while it is shown). */
const shown = new Map();
let observer = null;

// Title read at each show: a Live re-render or setTooltip() may have changed it since the instance was created.
const title = (element) => element.getAttribute('data-bs-title') ?? '';

/** The tooltip an aria-describedby names; null without one (the browser warns about getElementById('')). */
const tooltipById = (id) => (id ? document.getElementById(id) : null);

/**
 * Already hiding (a click hides it, then the page changes): its tip has lost "show", and Bootstrap still has the end of
 * the transition to run. Never dispose of it then: that queued end would throw (_isWithActiveTrigger on a disposed
 * instance).
 */
const isHiding = (tooltip) => tooltip?.classList.contains('show') === false;

if (window.matchMedia('(hover: hover)').matches) {
    new Tooltip(document.documentElement, { selector: SELECTOR, title });

    // A click acts: the tooltip goes (focus would otherwise keep it over the result).
    document.addEventListener('click', (event) => {
        const element = event.target instanceof Element ? event.target.closest(SELECTOR) : null;
        if (element) {
            Tooltip.getInstance(element)?.hide();
        }
    });
} else {
    new Tooltip(document.documentElement, { selector: TAP_SELECTOR, title, trigger: 'click' });

    // A tap anywhere else hides it (before that tap's own click: a tap on another chip then shows only that one).
    document.addEventListener('pointerdown', (event) => {
        for (const element of shown.keys()) {
            if (!(event.target instanceof Node && element.contains(event.target))) {
                Tooltip.getInstance(element)?.hide();
            }
        }
    }, { capture: true });
}

const timers = new WeakMap();
document.addEventListener('shown.bs.tooltip', (event) => {
    shown.set(event.target, event.target.getAttribute('aria-describedby'));
    watch();
    if (event.target.matches(TAP_SELECTOR) && !window.matchMedia('(hover: hover)').matches) {
        timers.set(event.target, setTimeout(() => Tooltip.getInstance(event.target)?.hide(), TAP_DELAY));
    }
});
document.addEventListener('hidden.bs.tooltip', (event) => {
    shown.delete(event.target);
    clearTimeout(timers.get(event.target));
    watch();
});
// Never in Turbo's snapshot: a page restored from the cache would show a tooltip nobody hovers.
document.addEventListener('turbo:before-cache', () => {
    for (const [element, tip] of shown) {
        const tooltip = tooltipById(tip);
        if (isHiding(tooltip)) {
            // Out of the snapshot at once; Bootstrap finishes on its own.
            tooltip.remove();
            element.removeAttribute('aria-describedby');
        } else {
            Tooltip.getInstance(element)?.dispose();
        }
    }
    shown.clear();
    watch();
});

/**
 * A Live re-render or a Turbo Stream may remove an element while its tooltip is on screen: Bootstrap would leave the
 * tooltip in <body>. Live's morphing may also reuse the element's node for another one (a Files panel row turned into
 * its rename field): still connected, but its attributes are the server's, so it no longer names its
 * tooltip. Bootstrap's own hide removes that attribute too, but fires "hidden" in the same call, before this runs.
 * A tooltip already hiding is left to finish (isHiding()).
 * Watched only while a tooltip is shown.
 */
function watch() {
    if (shown.size > 0 && !observer) {
        observer = new MutationObserver(() => {
            for (const [element, tip] of shown) {
                // Bootstrap finishes on its own and fires "hidden".
                if (isHiding(tooltipById(tip))) {
                    continue;
                }
                if (!element.isConnected || element.getAttribute('aria-describedby') !== tip) {
                    Tooltip.getInstance(element)?.dispose();
                    shown.delete(element);
                }
            }
            watch();
        });
        observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-describedby'] });
    } else if (0 === shown.size && observer) {
        observer.disconnect();
        observer = null;
    }
}

/**
 * Changes an element's tooltip (a controller's state: "Copied", "Stop"…), on screen too when it is shown.
 */
export function setTooltip(element, text) {
    element.setAttribute('data-bs-toggle', 'tooltip');
    element.setAttribute('data-bs-title', text);
    // Bootstrap links a shown tooltip to its element through aria-describedby.
    const tip = tooltipById(element.getAttribute('aria-describedby'));
    const inner = tip?.classList.contains('tooltip') ? tip.querySelector('.tooltip-inner') : null;
    if (inner) {
        inner.textContent = text;
        Tooltip.getInstance(element)?.update();
    }
}

/** Shows an element's tooltip now, if tooltips are on (a device that hovers) and it has one already. */
export function showTooltip(element) {
    Tooltip.getInstance(element)?.show();
}
