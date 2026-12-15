import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { setTooltip } from '../bootstrap/tooltips.js';

/*
 * Shows the names of the files chosen in the message composer's attachments input, as chips. A photo or a PDF that
 * the conversation's model will see as such starts with an eye, said in words to screen
 * readers and in the tooltip.
 * Usage (chat/_message_form.html.twig):
 *   <div data-controller="attachments" data-attachments-input-value="attachments-0" data-attachments-kinds-value='["image","pdf"]'
 *        data-attachments-image-value="…" data-attachments-pdf-value="…">
 *     <ul data-attachments-target="list"></ul> <template data-attachments-target="seen">(the eye icon)</template>
 *   </div>
 *
 * The input must stay outside the Live form (see the template), so it is found by its id.
 * Make this element data-skip-morph: each Live re-render replaces its content, and the new list shows the input's files
 * again (a send gives the input a new id, so the new list starts empty).
 *
 * Live notes the input of a `files|send` for good: it would send its files again with every later request (a re-render,
 * Stop), and empty it after each one, even when the server sent nothing (a turn still running, a limit) or failed (500).
 * So the input is taken back from Live as soon as a request carries its files (requestStarted()): they leave with the
 * next send only, and stay chosen until a send succeeds or one of them is refused (keepValue).
 */
// As App\Attachment\Attachment::IMAGE_TYPES and PDF_TYPE. The browser's type comes from the name: a hint only, the
// server reads the content.
const KINDS = { 'image/jpeg': 'image', 'image/png': 'image', 'image/webp': 'image', 'application/pdf': 'pdf' };

/** What Live holds instead of the input once its files are sent: no files to send, nothing to empty. */
const NO_FILES = document.createElement('input');

export default class extends Controller {
    static targets = ['list', 'seen'];
    static values = { input: String, keep: Boolean, kinds: Array, image: String, pdf: String };

    initialize() {
        this.show = this.show.bind(this);
        this.requestStarted = this.requestStarted.bind(this);
    }

    async connect() {
        const component = await getComponent(this.element.closest('[data-controller~="live"]'));
        // Left meanwhile (Turbo).
        if (this.element.isConnected) {
            this.component = component;
            this.component.on('request:started', this.requestStarted);
        }
    }

    disconnect() {
        this.component?.off('request:started', this.requestStarted);
        this.input?.removeEventListener('change', this.show);
    }

    // On connection, and each time a re-render replaced the list.
    listTargetConnected() {
        const input = document.getElementById(this.inputValue);
        // Sent (the input has a new id) or refused: no longer chosen.
        if (this.input && (this.input !== input || !this.keepValue)) {
            this.input.value = '';
        }
        this.input?.removeEventListener('change', this.show);
        this.input = input;
        this.input?.addEventListener('change', this.show);
        this.show();
    }

    /** Live has read the files of this request already: what changes here is for the next ones. */
    requestStarted({ files }) {
        if (this.input && this.input.name in files) {
            this.component.files(this.input.name, NO_FILES);
            // As a choice does: Live notes the input for the next `files|send`.
            this.input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    show() {
        this.listTarget.replaceChildren(...Array.from(this.input?.files ?? [], (file) => {
            const chip = document.createElement('li');
            chip.className = 'composer-file badge rounded-pill bg-body-secondary text-body border';
            const kind = KINDS[file.type];
            const seen = this.kindsValue.includes(kind) ? this[`${kind}Value`] : '';
            if (seen !== '' && this.hasSeenTarget) {
                chip.append(this.seenTarget.content.cloneNode(true));
            }
            // textContent: a file name is never read as HTML.
            chip.append(document.createTextNode(file.name));
            if (seen !== '') {
                const said = document.createElement('span');
                said.className = 'visually-hidden';
                said.textContent = ` ${seen}`;
                chip.append(said);
            }
            // A long name is cut by CSS: the whole name in a tooltip, with what the model will do of it.
            setTooltip(chip, seen === '' ? file.name : `${file.name} · ${seen}`);
            return chip;
        }));
    }
}
