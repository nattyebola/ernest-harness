import { Controller } from '@hotwired/stimulus';
import { setTooltip, showTooltip } from '../bootstrap/tooltips.js';

/*
 * Copies a value to the clipboard on click, then says so for a moment: class "copied" (app.css shows the button's
 * check mark icon in place of its usual one) or "copy-failed" (its cross), its Bootstrap tooltip, and the role="status" element right
 * after the button when there is one (a screen reader hears "Copied" / "Copy failed").
 * Usage: <button data-controller="clipboard" data-action="clipboard#copy" data-clipboard-text-value="…"
 *                data-clipboard-done-value="Copied" data-clipboard-failed-value="Copy failed">
 *        <span class="visually-hidden" role="status"></span>
 * Used by the debug message id ("i") and the bubbles' copy button (chat/_copy.html.twig).
 */

const FEEDBACK_MS = 1500;
/** The last message said: VoiceOver skips a message identical to the previous one. */
let lastSaid = '';

// The Clipboard API needs a secure context (https, localhost, 127.0.0.1): elsewhere (plain http from a tablet) the
// bubbles' copy buttons could copy nothing, and app.css hides them. A flag on <html>, which neither Turbo nor Live
// replace: toggling each button's hidden attribute did not hold, a Live re-render put the server's attribute back.
if (!window.isSecureContext || !navigator.clipboard) {
    document.documentElement.dataset.clipboard = 'none';
}

export default class extends Controller {
    static values = { text: String, done: String, failed: String };

    async copy(event) {
        // Inside a tool call's <summary>: copy without unfolding it.
        event.preventDefault();
        event.stopPropagation();
        let copied = true;
        try {
            await navigator.clipboard.writeText(this.textValue);
        } catch {
            copied = false;
        }
        // The tooltip before the first copy comes back afterwards (never the copied text: a whole bubble for the copy
        // button).
        this.title ??= this.element.getAttribute('data-bs-title') ?? '';
        const message = copied ? this.doneValue : this.failedValue;
        clearTimeout(this.timer);
        this.element.classList.toggle('copied', copied);
        this.element.classList.toggle('copy-failed', !copied);
        if (message) {
            setTooltip(this.element, message);
            showTooltip(this.element);
        }
        this.say(message);
        this.timer = setTimeout(() => {
            this.element.classList.remove('copied', 'copy-failed');
            setTooltip(this.element, this.title);
            this.say('');
        }, FEEDBACK_MS);
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    say(message) {
        const status = this.element.nextElementSibling;
        if (!status?.matches('[role="status"]')) {
            return;
        }
        if ('' !== message) {
            // A no-break space, not read aloud, makes a repeated message differ from the previous one.
            message = message === lastSaid ? `${message} ` : message;
            lastSaid = message;
        }
        status.textContent = message;
    }
}
