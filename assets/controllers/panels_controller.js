import { Controller } from '@hotwired/stimulus';
import { Tooltip } from 'bootstrap';

/*
 * Folding side panels of the conversation pages (templates/chat/layout.html.twig; one side, "left"). The folded sides
 * are kept in a cookie ("left") that Twig reads, so that the next page renders already folded, without a flash.
 * No built-in Bootstrap, Turbo or Live way remembers a client-side state across pages: hence this controller.
 * Two buttons per side (chat/_panel_toggle.html.twig): at the top of the open panel, and in the conversation's
 * header once it is folded. Each names its side; a Live re-render may replace the header's, so every button of that
 * side is updated, and the focus goes to the one now shown: the button just pressed has disappeared with its panel
 * (or, unfolding, from the header).
 * Usage: <div data-controller="panels" data-panels-cookie-value="…">
 *            <aside data-panels-target="panel" data-side="left"> …
 *            <button data-action="panels#toggle" data-panels-side-param="left"> …
 */
export default class extends Controller {
    static targets = ['panel'];
    static values = { cookie: String };

    toggle({ currentTarget, detail, params: { side } }) {
        const panel = this.panelTargets.find((p) => p.dataset.side === side);
        if (!panel) {
            return;
        }
        const folded = panel.classList.toggle('folded');
        const buttons = this.element.querySelectorAll(`[data-action~="panels#toggle"][data-panels-side-param="${side}"]`);
        buttons.forEach((button) => button.setAttribute('aria-expanded', String(!folded)));
        // The button pressed is now hidden (offsetParent null): its tooltip goes with it, the focus to the one shown.
        Tooltip.getInstance(currentTarget)?.hide();
        // From the keyboard only (detail 0 for Enter or Space): focus shows the other button's tooltip
        // (assets/bootstrap/tooltips.js), which says where the focus went; after a click it would stay over the header
        // until the next click (Bootstrap shows it in a timeout, so hiding it right after focus() comes too early).
        if (0 === detail) {
            Array.from(buttons).find((button) => button !== currentTarget && null !== button.offsetParent)?.focus();
        }

        const sides = this.panelTargets.filter((p) => p.classList.contains('folded')).map((p) => p.dataset.side);
        // A year; Lax: sent on top-level navigations only; Secure under https (never sent in clear once the site is
        // served over https). Read server-side to set CSS classes, nothing else.
        const secure = 'https:' === window.location.protocol ? '; Secure' : '';
        document.cookie = `${this.cookieValue}=${sides.join('.')}; path=/; max-age=31536000; SameSite=Lax${secure}`;
    }
}
