import { Controller } from '@hotwired/stimulus';

/*
 * Ctrl+Enter (Cmd+Enter on macOS) submits the form instead of inserting a line break.
 * Usage: <textarea data-controller="submit-shortcut" data-action="keydown->submit-shortcut#submit">
 */
export default class extends Controller {
    // autofocus only works on page load: the text area a Live re-render puts back after a send
    // (new id, see ConversationView) takes the focus itself, so the next message can be typed right away.
    connect() {
        if (this.element.autofocus) {
            this.element.focus();
        }
    }

    submit(event) {
        if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey) || event.isComposing) {
            return;
        }
        event.preventDefault();
        const form = this.element.form;
        // Like a touch on the send button: nothing while Live disables it (data-loading, a request running), nor for a
        // held key. Otherwise Live queues a second "send", which goes out with the emptied field.
        const send = form ? [...form.elements].find((element) => 'submit' === element.type) : null;
        if (!form || event.repeat || send?.disabled) {
            return;
        }
        // requestSubmit() fires the submit event (HTML validation, Turbo), unlike submit().
        form.requestSubmit();
    }
}
