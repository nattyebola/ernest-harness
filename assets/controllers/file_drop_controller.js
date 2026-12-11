import { Controller } from '@hotwired/stimulus';

/*
 * Makes a whole area (the file manager's modal, the card of "My files") a drop zone: files dropped anywhere in it go
 * to the manager's file input, which sends them as if they had been chosen.
 * Usage: <div class="modal-content file-drop-target" data-controller="file-drop">…<twig:FileManager />…</div>
 *
 * Necessary (AGENTS.md): no built-in UX/Live way makes an area larger than an input receive a drop. The input is found
 * at drop time: Live replaces it after each upload. Live notes the files on "input" and runs the upload on "change",
 * the events a choice fires, in that order.
 */
export default class extends Controller {
    connect() {
        this.depth = 0;
    }

    enter(event) {
        if (!this.carriesFiles(event)) {
            return;
        }
        event.preventDefault();
        // dragenter/dragleave fire for every child crossed: counted, so the zone stays marked until the drag leaves it.
        this.depth += 1;
        this.element.classList.add('is-dragging');
    }

    over(event) {
        if (!this.carriesFiles(event)) {
            return;
        }
        // Without it, the browser opens the dropped file instead.
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
    }

    leave(event) {
        if (!this.carriesFiles(event)) {
            return;
        }
        this.depth = Math.max(0, this.depth - 1);
        if (0 === this.depth) {
            this.element.classList.remove('is-dragging');
        }
    }

    drop(event) {
        if (!this.carriesFiles(event)) {
            return;
        }
        event.preventDefault();
        this.depth = 0;
        this.element.classList.remove('is-dragging');
        const input = this.element.querySelector('input.file-pick-input');
        if (!input || 0 === event.dataTransfer.files.length) {
            return;
        }
        input.files = event.dataTransfer.files;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    carriesFiles(event) {
        return Array.from(event.dataTransfer?.types ?? []).includes('Files');
    }
}
