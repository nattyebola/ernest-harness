import { Controller } from '@hotwired/stimulus';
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
 * Live empties a file input after the request that carried its files, even when the server sent nothing (a turn still
 * running, a limit) and after an error (500), which re-renders nothing: the files chosen are given back to it then,
 * unless one of them was refused (keepValue).
 */
// As App\Attachment\Attachment::IMAGE_TYPES and PDF_TYPE. The browser's type comes from the name: a hint only, the
// server reads the content.
const KINDS = { 'image/jpeg': 'image', 'image/png': 'image', 'image/webp': 'image', 'application/pdf': 'pdf' };

/** The files chosen in each input: an input of the same id on another page is another element. */
const chosen = new WeakMap();

export default class extends Controller {
    static targets = ['list', 'seen'];
    static values = { input: String, keep: Boolean, kinds: Array, image: String, pdf: String };

    initialize() {
        this.changed = this.changed.bind(this);
        this.failed = this.failed.bind(this);
    }

    connect() {
        // assets/live/request_error.js
        document.addEventListener('app:live-error', this.failed);
    }

    disconnect() {
        document.removeEventListener('app:live-error', this.failed);
        this.input?.removeEventListener('change', this.changed);
    }

    // On connection, and each time a re-render replaced the list.
    listTargetConnected() {
        this.input?.removeEventListener('change', this.changed);
        this.input = document.getElementById(this.inputValue);
        this.input?.addEventListener('change', this.changed);
        if (!this.keepValue) {
            chosen.delete(this.input);
        }
        this.giveBack();
        this.show();
    }

    failed(event) {
        if (event.target.contains(this.element)) {
            this.giveBack();
        }
    }

    /** The files chosen, to the input Live emptied. */
    giveBack() {
        const files = chosen.get(this.input) ?? [];
        if (files.length > 0 && 0 === this.input.files.length) {
            const transfer = new DataTransfer();
            files.forEach((file) => transfer.items.add(file));
            this.input.files = transfer.files;
            // As a choice does: Live sends the files it noted on this event.
            this.input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    changed() {
        chosen.set(this.input, Array.from(this.input.files));
        this.show();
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
