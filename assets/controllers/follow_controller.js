import { Controller } from '@hotwired/stimulus';

/*
 * Keeps the end of the conversation in view (ConversationView): the composer is docked at the bottom of the window
 * (sticky), so whatever the thread gains below the window's bottom slides under it. While the page is scrolled to
 * its end, every growth (the question just sent, a turn being written, the final re-render) scrolls to the new end;
 * a user who scrolled up to read stays where they are. Sending always comes back to the end.
 *
 * Opening a fold (<details>: tool calls, compaction) is not followed: the page keeps its place, so the fold's
 * content shows from its start. Only a fold the user opens or closes (a click on its <summary>, Enter and Space
 * included): a running turn renders its command rows open, and inserting an open <details> fires `toggle` too, which
 * once stopped the following at the turn's first command.
 *
 * Only scrolling up stops the following: a scroll event is dispatched a frame after scrollToEnd(), and a re-render
 * landing in between leaves the page short of its new end without the user moving.
 *
 * Opened on #latest (a conversation link, the first message's redirect), the page starts at the end and follows it
 * while the blocks above draw themselves (diagrams, maps, formulas), a reload (F5) included:
 * Turbo hands the scroll restoration back to the browser before the page unloads, and a browser's reload puts the
 * page back where it was, ignoring the anchor, then the blocks drawn afterwards shift it.
 *
 * It also keeps the heights of the docked composer and of the floating header in --composer-dock-height and
 * --chat-header-height on <html>, the page's scroll-padding-bottom and -top (app.css): what gets the focus, or a
 * find-in-page match, is scrolled clear of both (WCAG 2.4.11).
 *
 * And it tells when the site bar (base.html.twig's navbar) has scrolled out of the window: html.site-nav-away, which
 * brings the conversations and the site's menu into the floating header (chat/_model.html.twig). On <html>: a Live re-render of the header
 * keeps it. CSS scroll-state queries could tell it alone, but they are not Baseline yet.
 */
const SLACK = 64; // px from the end still counted as "at the end" (rounding, the mobile address bar)
// Each floating bar, by the CSS property that carries its height.
const BARS = { '--composer-dock-height': '.composer-dock', '--chat-header-height': '.chat-header' };

export default class extends Controller {
    connect() {
        const latest = window.location.hash === '#latest';
        if (latest) {
            // Before the browser restores the former position of a reload (once the page is loaded).
            history.scrollRestoration = 'manual';
        }
        this.following = latest || this.atEnd();
        this.toggled = false;
        this.lastY = window.scrollY;
        this.onScroll = () => {
            const up = window.scrollY < this.lastY;
            this.lastY = window.scrollY;
            this.following = this.atEnd() || (this.following && !up);
        };
        window.addEventListener('scroll', this.onScroll, { passive: true });
        this.bars = new Map();
        this.barObserver = new ResizeObserver(() => this.measureBars());
        this.watchBars();
        this.observer = new ResizeObserver(() => this.grown());
        this.observer.observe(this.element);
        this.navObserver = new IntersectionObserver(([entry]) => {
            document.documentElement.classList.toggle('site-nav-away', !entry.isIntersecting);
        });
        const nav = document.querySelector('nav.navbar');
        if (nav) {
            this.navObserver.observe(nav);
        }
        if (latest) {
            this.scrollToEnd();
        }
    }

    disconnect() {
        window.removeEventListener('scroll', this.onScroll);
        this.observer.disconnect();
        this.barObserver.disconnect();
        this.navObserver.disconnect();
        document.documentElement.classList.remove('site-nav-away');
        Object.keys(BARS).forEach((property) => document.documentElement.style.removeProperty(property));
    }

    // The dock grows with the text area, the header with a title being edited; a re-render may also replace them, so
    // they are looked up again on each change.
    watchBars() {
        const changed = Object.entries(BARS).some(([property, selector]) => this.element.querySelector(selector) !== this.bars.get(property));
        if (changed) {
            this.barObserver.disconnect();
            for (const [property, selector] of Object.entries(BARS)) {
                const bar = this.element.querySelector(selector);
                this.bars.set(property, bar);
                if (bar) {
                    this.barObserver.observe(bar);
                }
            }
        }
        this.measureBars();
    }

    measureBars() {
        for (const [property, bar] of this.bars) {
            if (bar) {
                document.documentElement.style.setProperty(property, `${bar.offsetHeight}px`);
            } else {
                document.documentElement.style.removeProperty(property);
            }
        }
    }

    // data-action: submit (the composer's form) and click (a fold's <summary>; any other click is ignored).
    sent() {
        this.following = true;
        this.scrollToEnd();
    }

    folded(event) {
        if (event.target.closest('summary')) {
            this.toggled = true;
        }
    }

    grown() {
        this.watchBars();
        if (this.toggled) {
            this.toggled = false;
            this.following = this.atEnd();

            return;
        }
        if (this.following) {
            this.scrollToEnd();
        }
    }

    atEnd() {
        const root = document.documentElement;

        return root.scrollHeight - (window.scrollY + window.innerHeight) <= SLACK;
    }

    scrollToEnd() {
        // instant: Bootstrap makes scrolling smooth, which would trail behind a turn being written.
        window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' });
    }
}
