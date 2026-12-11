// A Bootstrap dropdown closed by choosing one of its items gives the focus back to its toggle.
//
// Bootstrap does it on Escape only: an item chosen by a click, Enter or Space keeps the focus inside the menu it has
// just hidden, and the browser drops it to <body> (WCAG 2.4.3; Modern Web Guidance, menu: "closing must not leave focus
// inside hidden content", the focus goes back to the trigger). The composer's model choice re-renders its Live
// component right after: the focus is then back on its toggle, kept by the morphing, not lost. No built-in way
// (Bootstrap, Turbo, Live); a focus that already left the menu (a click elsewhere, Tab) is left where it is.
document.addEventListener('hide.bs.dropdown', (event) => {
    const toggle = event.target;
    const menu = document.activeElement?.closest('.dropdown-menu');
    if (toggle instanceof HTMLElement && menu?.parentElement?.contains(toggle)) {
        toggle.focus();
    }
});
