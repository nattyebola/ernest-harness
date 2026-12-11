// An answer's diagram, figure, map or image shown full screen in #enlarge-modal (chat/layout.html.twig). The picture is
// itself a Bootstrap modal toggle (data-enlarge, a button around it, no separate "Enlarge"): Bootstrap opens the modal
// and gives the focus back to that picture on close.
//
// The modal takes the button's data-enlarge-title. A figure, a map or an image (data-enlarge="copy") is copied in: its
// parts marked data-enlarge-part (the image, a map's legend and missing places), the image fitted to the screen by its
// own ratio. A diagram is drawn in by its own controller (diagram#enlarge, which runs before this, on the button).
//
// Delegated on the document: answers come and go with Live re-renders and Turbo visits.
const MODAL = 'enlarge-modal';

document.addEventListener('show.bs.modal', (event) => {
    const trigger = event.relatedTarget;
    if (MODAL !== event.target.id || !(trigger instanceof HTMLElement) || !trigger.hasAttribute('data-enlarge')) {
        return;
    }
    const title = event.target.querySelector('[data-enlarge-title]');
    if (title && trigger.dataset.enlargeTitle) {
        title.textContent = trigger.dataset.enlargeTitle;
    }
    if ('copy' !== trigger.dataset.enlarge) {
        return;
    }

    // A carousel of photos (chat/_image.html.twig): only the photo shown, with its credits.
    const parts = [...(trigger.closest('figure')?.querySelectorAll('[data-enlarge-part]') ?? [])]
        .filter((part) => !part.closest('.carousel-item:not(.active)'))
        .map((part) => {
            const copy = part.cloneNode(true);
            if (copy instanceof HTMLImageElement && part.naturalWidth && part.naturalHeight) {
                copy.style.setProperty('--enlarge-ratio', String(part.naturalWidth / part.naturalHeight));
            }

            return copy;
        });
    event.target.querySelector('[data-enlarge-body]')?.replaceChildren(...parts);
});
