// Custom Turbo Stream action: <turbo-stream action="live_render" targets="#files-button, #context-status">.
//
// The bridge between Mercure and Live Components, which have none built in: the worker only says
// "this changed" (no HTML in the Mercure message), and each targeted Live Component re-renders itself
// from the server, with the same template as on a page load.
//
// One render at a time per component: signals that arrive meanwhile are merged into a single
// follow-up render, so a burst of signals costs at most two requests.
import { StreamActions } from '@hotwired/turbo';
import { getComponent } from '@symfony/ux-live-component';

const running = new WeakMap();

async function render(element) {
    const state = running.get(element);
    if (state) {
        state.again = true;
        return;
    }
    const current = { again: false };
    running.set(element, current);
    try {
        const component = await getComponent(element);
        do {
            current.again = false;
            await component.render();
        } while (current.again);
    } catch (error) {
        // A failed render (network, expired session) must not block the next signals.
        console.error('live_render failed', error);
    } finally {
        running.delete(element);
    }
}

StreamActions.live_render = function () {
    this.targetElements.forEach(render);
};

// Mercure does not replay what was published before the page subscribed (nor during a network cut), so a turn that
// ended in between would keep its "thinking…" bubble until reload. When the subscription opens (the element
// <turbo-mercure-stream-source> gets its "connected" attribute), the components it feeds re-render once from the
// server, which already holds the turn's state: whatever was missed is caught up. On the first opening of a freshly
// rendered page, only when a turn is on screen (nothing else can be stale yet); on every reopening, and for a page
// restored from Turbo's cache (its element arrives with "connected" already set), always.
// The ids LivePublisher signals at the end of a turn, all of them: the composer's "Context" and the conversation list too.
const CATCH_UP = ['conversation', 'context-status', 'files-button', 'file-manager', 'conversation-list'];
const opened = new WeakSet();

new MutationObserver((mutations) => {
    for (const { target, oldValue } of mutations) {
        if (target.localName !== 'turbo-mercure-stream-source' || !target.hasAttribute('connected')) {
            continue;
        }
        // "connected" rewritten while the same subscription stays open: nothing was missed.
        if (opened.has(target) && oldValue !== null) {
            continue;
        }
        const fresh = !opened.has(target) && oldValue === null;
        opened.add(target);
        if (!fresh || document.querySelector('#conversation [id^="turn-"]')) {
            CATCH_UP.map((id) => document.getElementById(id)).filter(Boolean).forEach(render);
        }
    }
}).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['connected'], attributeOldValue: true });
