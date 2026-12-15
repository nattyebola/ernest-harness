import './stimulus_bootstrap.js';
// Bootstrap JS (dropdowns, dismissible alerts), served by AssetMapper with no build step. Its CSS, or the account's
// Bootswatch theme, is linked by base.html.twig (theme_stylesheet()).
import 'bootstrap';
import './styles/app.css';
// Mercure → Live Components bridge (Turbo Stream action "live_render").
import './turbo/live_render.js';
// data-turbo-confirm asks through a Bootstrap modal, in the account's theme.
import './turbo/confirm.js';
// Bootstrap tooltips for [data-bs-toggle="tooltip"], never the browser's title attribute.
import './bootstrap/tooltips.js';
// Drawers and dialogs are closed on another page, and never kept open in Turbo's cache (Back).
import './bootstrap/overlays.js';
// A dropdown item chosen by a click or Enter gives the focus back to the dropdown's toggle (Bootstrap: Escape only).
import './bootstrap/dropdowns.js';
// An answer's diagram, figure, map or image enlarged full screen by a click on it.
import './bootstrap/enlarge.js';
// The focus put back after a Live re-render or a Turbo visit took it away (data-focus-after-render, data-focus-invalid).
import './live/focus.js';
// A Live request that failed, told to the controllers inside the component.
import './live/request_error.js';
