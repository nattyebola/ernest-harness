// Turbo's data-turbo-confirm through a Bootstrap modal (#confirm-modal, base.html.twig) instead of the browser's
// confirm(), which no theme reaches. Resolves once the modal is fully hidden, so that the page Turbo then loads
// never inherits its backdrop.
//
// The accept button says the form's data-confirm-label ("Delete" for DeleteButton: never the item's name, which the
// question gives), else the submitter's text, in the form's data-confirm-button class (btn-danger for DeleteButton),
// btn-primary otherwise.
import { config } from '@hotwired/turbo';
import { Modal } from 'bootstrap';

config.forms.confirm = (message, form, submitter) => {
    const element = document.getElementById('confirm-modal');
    if (!element) {
        // Every page extends base.html.twig: only a broken template gets here. Never the browser's dialog
        // (everything through Bootstrap): nothing is submitted, and the console says why.
        console.error('data-turbo-confirm: #confirm-modal is missing from the page (base.html.twig).');

        return Promise.resolve(false);
    }

    const accept = element.querySelector('[data-confirm-accept]');
    const cancel = element.querySelector('[data-bs-dismiss="modal"]');
    element.querySelector('[data-confirm-message]').textContent = message;
    accept.textContent = form.dataset.confirmLabel || submitter?.textContent.trim() || accept.dataset.confirmAccept;
    accept.className = `btn ${form.dataset.confirmButton ?? 'btn-primary'}`;

    return new Promise((resolve) => {
        const modal = Modal.getOrCreateInstance(element);
        let confirmed = false;
        const onAccept = () => {
            confirmed = true;
            modal.hide();
        };
        // Cancel takes the focus: Enter right after the click must not delete.
        const onShown = () => cancel.focus();
        accept.addEventListener('click', onAccept);
        element.addEventListener('shown.bs.modal', onShown, { once: true });
        element.addEventListener('hidden.bs.modal', () => {
            accept.removeEventListener('click', onAccept);
            element.removeEventListener('shown.bs.modal', onShown);
            // The focus goes back to the button that asked (Bootstrap returns it only when its data API opens the
            // modal, never after show()), not to <body>, where the keyboard would start over: on Cancel or Escape,
            // and once confirmed too, for a submission that stays on the page (a Turbo Stream re-renders a Live
            // Component, whose data-focus-after-render then moves it on: the Files panel's delete).
            if (submitter?.isConnected) {
                submitter.focus();
            }
            resolve(confirmed);
        }, { once: true });
        modal.show();
    });
};
