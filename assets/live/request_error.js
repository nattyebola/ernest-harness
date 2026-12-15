// Live's "response:error" hook (an answer that is not a render: a 500) as a DOM event, "app:live-error", dispatched on
// the component's element: a Stimulus controller inside it listens without waiting for the component to be there
// (attachments_controller.js). Nothing is re-rendered then, so no controller is told otherwise.
const watched = new WeakSet();

document.addEventListener('live:connect', ({ detail: { component } }) => {
    // A component reconnects (Turbo's cache, Back): its hook is already there.
    if (watched.has(component)) {
        return;
    }
    watched.add(component);
    component.on('response:error', () => component.element.dispatchEvent(new CustomEvent('app:live-error', { bubbles: true })));
});
