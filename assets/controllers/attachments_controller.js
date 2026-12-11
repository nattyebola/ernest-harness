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
 * Put this element in a data-skip-morph wrapper (or make it one): each Live re-render replaces it, and connect()
 * lists the input's files again (a send gives the input a new id, so the new list starts empty).
 */
// As App\Attachment\Attachment::IMAGE_TYPES and PDF_TYPE. The browser's type comes from the name: a hint only, the
// server reads the content.
const KINDS = { 'image/jpeg': 'image', 'image/png': 'image', 'image/webp': 'image', 'application/pdf': 'pdf' };

export default class extends Controller {
    static targets = ['list', 'seen'];
    static values = { input: String, kinds: Array, image: String, pdf: String };

    connect() {
        this.input = document.getElementById(this.inputValue);
        this.show = this.show.bind(this);
        this.input?.addEventListener('change', this.show);
        this.show();
    }

    disconnect() {
        this.input?.removeEventListener('change', this.show);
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
