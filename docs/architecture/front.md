# Front

Read before touching `templates/`, `assets/`, `importmap.php`, `src/Twig/`, `src/Form/`, `src/Theme/`,
`src/Chat/LivePublisher.php`, `src/Chat/TranscriptBuilder.php` or `translations/`. The rules (Live Components for the
whole UI, "Everything through Bootstrap", vendor themes, icons, CSP nonce, mobile first) are in `AGENTS.md`, "Front";
this document describes how they are implemented. How each answer block is drawn (diagrams, formulas, figures, maps,
scenes, images, choices) is in [`../rendering.md`](../rendering.md); the security headers in
[`../security.md`](../security.md).

## Stack

| Layer | What | Where |
|---|---|---|
| Markup | Server-rendered Twig, Bootstrap 5.3 (`form_themes: bootstrap_5_layout.html.twig`) | `templates/` |
| Interactive UI | Live Components (`symfony/ux-live-component`), state on the server | `src/Twig/Components/`, `templates/components/` |
| Push from the worker | Turbo Streams over Mercure: a signal, never HTML | `src/Chat/LivePublisher.php`, `assets/turbo/live_render.js` |
| Browser-only behaviour | A few Stimulus controllers, a few plain modules | `assets/controllers/`, `assets/bootstrap/`, `assets/turbo/`, `assets/live/` |
| Assets | AssetMapper + importmap, no Node build | `importmap.php`, `assets/vendor/`, `assets/lib/` |
| Look | One Bootswatch theme per account (26), our own `assets/styles/app.css` on top | `src/Theme/` |
| Icons | Bootstrap Icons through symfony/ux-icons, committed | `assets/icons/bi/` |

Kept as plain Twig on purpose: the login page (`form_login` needs a plain POST), `DeleteButton` (a POST form with
`data-turbo-confirm`) and read-only lists (the admin's user list, an account's conversations, failed messages).

## Live Components

Each component renders from the database (message store, `TurnProgress`, workspace), so a page load and a live update
use the same template. Every Live request is a new HTTP request that runs the component as a controller: admin
components carry `#[IsGranted('ROLE_ADMIN')]` on the class, conversation components re-check access in
`#[PostHydrate]` through `App\Security\ConversationAccess` (the conversation is a prop, out of an attribute's reach),
even though their props are signed.

### Conversation pages

| Component | Id | Renders | Actions / listens to |
|---|---|---|---|
| `NewConversation` | — | The composer centred on `/` (`.chat-new`) with the model choice | `send`: asks `MessageSender::refusal()`, checks the attachments, creates the conversation and its first turn through `MessageSender`, redirects to `chat_show#latest`. Refused: nothing is created, the text stays |
| `ConversationView` | `conversation` | Header (`chat/_model.html.twig`), stored thread before the running turn, last failure note, the active turn's `Turn`, the docked composer, the `#latest` anchor | `send` (attachments stored in `scratch/`, emits `files:changed`), `stop` (`TurnStopper`); listens to `choices:answered` |
| `ConversationTitle` | `conversation-title` | The `h1`, a quiet pencil, and in edit mode the field (`ConversationTitleType`, ≤ `Conversation::TITLE_LENGTH`) | `edit`, `cancel`, `rename` (does not touch `updatedAt`; emits `conversation:renamed`). Its own component so that `ConversationView`'s re-renders leave an open field alone |
| `Turn` | `turn-{turnId}` | One running turn: its question until stored, one bubble with what it stored, the announced calls, its place in the queue, then `TurnAnswer` | — |
| `TurnAnswer` | `turn-answer-{turnId}` | The text being written (every block a skeleton), `hidden` while empty; reads `TurnProgress::state()` only | Re-rendered alone at each text tick (about 5 a second), so a tick carries the text, not the bubble |
| `ChoicesForm` | `choices-<message id>` | A final answer holding ```choices blocks (see `../rendering.md`) | `answer`, `choose` (refused as `send` is, the answers kept; emits `choices:answered`). Its `round` changes at each answer, so that it opens again even if its turn ended before the view rendered it closed (Live skips a child whose props did not change) |
| `ContextButton` | `context-status` | The composer's "Context" dropup: context gauge, the conversation's cost, the owner's monthly share | — |
| `FilesButton` | `files-button` | "Files" at the end of the header, with the count of `scratch/` (`WorkspaceFiles::countOf()`, no badge at 0) | listens to `files:changed` |
| `FileManager` | `file-manager` | A file manager in the conversation's modal (`#file-manager-modal`), on `/files` and on `/admin/library` (prop `library`, admins only, checked in `scope()`; tabs per shelf, the shipped one read-only): tabs "My files" / "This conversation", breadcrumb, upload, new folder, zip, per-entry "⋮" menu (download, rename, move, keep, delete in the row), folded image previews | `open`, `upload`, `newFolder`, `createFolder`, `editName`, `rename`, `askMove`, `move`, `askDelete`, `delete`, `keepFile`, `zip`, `cancel`; listens to `files:changed`. No refresh button: its actions, the worker's signals and the composer's upload re-render it. Changing buttons are disabled while a turn may read the place shown (`getChangeable()`) and the server refuses too |
| `ConversationList` | `conversation-list` | The account's conversations (rows `conversation-row-<uuid>`), or the full-text search's results (`search-hit-<uuid>`) while the writable prop `query` holds text | `clear`; listens to `conversation:renamed` (an empty listener: being called re-renders it) |

Live skips a child whose props did not change: re-rendering `ConversationView` does not re-render its `Turn` children.
`TranscriptBuilder::build($conversation, $from, $until)` splits the stored history: the thread is everything before
the `storedBefore` of the first running turn, each running turn renders from its own `storedBefore`.
`TranscriptBuilder::fold()` puts every agent entry after a question into one bubble (`.chat-bubble`, parts rendered by
`chat/_part.html.twig`) and folds consecutive calls into one `<details class="chat-commands">` row (id
`commands-<first call's message id>`, so Live keeps an opened one open).

### Administration and preferences

| Component | Page | Notes |
|---|---|---|
| `ProfileForm` | `/profile` | Language, time zone, theme, voice and reading-aloud preferences. Root has `data-turbo="false"` so Live follows the save's redirect with a full load (a new language or theme changes the whole page). A re-render submits the form into the signed-in `User` unvalidated: nothing in a render may flush |
| `PasswordForm` | `/profile/password` | `norender\|*`; passwords never come back in props. The former password is not asked for `PasswordReset::WINDOW_SECONDS` (15 min) after a reset link was opened |
| `PasswordResetLink` | `/admin/users/{id}/edit` | Creates a reset link for the admin to hand over; see `../security.md` |
| `UserForm` | `/admin/users/new`, `/admin/users/{id}/edit` | `norender\|*`; an account deleted meanwhile answers 404 (`#[PostHydrate]`), never created again |
| `ConnectorList` | `/admin/connectors` | A list of connectors, then the panel of the selected one (`?connector=<key>`, `UrlMapping`); details in `../connectors.md` |
| `VoiceConnectorList` | `/admin/voice` | Speech and transcription connectors as cards, never deleted; details in `../voice.md` |
| `OpenRouterCatalog` | `/admin/openrouter` | Model comparison table, filters in a `<search>`, sortable headers; details in `../connectors.md` |
| `SharingForm` | `/admin/quotas` | Token envelope, turn budget, dollar net, each account's share; details in `../users.md` |
| `SystemPromptForm` | `/admin/system-prompt`, `/admin/system-prompt/{id}` | Additional instructions (global page only) and the override, one Bootstrap tab per language (macro `language_texts`); details in `../system-prompt.md` |
| `EvalLauncher`, `EvalSeriesList`, `EvalSeriesView` | `/admin/evals` | Details in `../evals.md` |

`Twig\Components\Table\SortedPages` (trait) and the macros of `templates/components/_table.html.twig` (`sort_header`,
`pagination`) are shared by the sorted, paginated tables (`OpenRouterCatalog`, `EvalSeriesList`): reuse them for a new
one.

### Twig components

- `CloseButton` (anonymous, `templates/components/CloseButton.html.twig`): **every close cross** (modals, drawers,
  alerts), never a bare `.btn-close`. `<twig:CloseButton dismiss="modal" />`,
  `<twig:CloseButton dismiss="offcanvas" target="#{{ id }}" />`. It draws `bi:x-lg` in the text colour
  (`.btn-close-text`): Bootstrap's own cross is a picture that several dark themes ship white, black once inverted.
- `DeleteButton`: a POST form with a CSRF token and `data-turbo-confirm` (red accept button through
  `data-confirm-button="btn-danger"`, its text through `data-confirm-label`: the action alone, the question names the
  item), `.btn-quiet .btn-quiet-danger`.
  `<twig:DeleteButton :action="path(…)" tokenId="…" :confirm="'…'|trans" />`. `compact`: a cross (or `icon`), the label
  kept as `aria-label`; name the item in `label` (a compact button's tooltip replaces `aria-describedby`, so do not
  pass `describedBy` with it). `fields`: hidden fields; what names the item goes there, never in `action` (Turbo does
  not handle an action ending in a file extension).
- Prefer a component with typed props over a partial with loose variables when a fragment is reused.

## Turbo Streams over Mercure

The agent loop runs in the worker, which renders no HTML: it writes the turn's state and sends a signal; the browser
asks the components to re-render.

| Step | Where |
|---|---|
| The page subscribes to its private topic | `turbo_stream_from(topic, private: true)`, topic `ConversationTopic::of()`. `ConversationController::show()` adds the owner's pattern to the Mercure JWT cookie (`ConversationTopic::ownedBy()`, a `urlpattern` grant), so the one cookie shared by every tab covers all the owner's conversations |
| The worker writes the state | `App\Chat\TurnProgress`: the `turn` table, plus `turns.cache` for what changes several times a second (partial text, announced calls) |
| The worker signals | `LivePublisher::refresh($conversation, ...$ids)` publishes `<turbo-stream action="live_render" targets="#turn-…, #files-button, …">`, no HTML. A cost changed outside a turn (reading aloud, transcription, a cost settled later): `LivePublisher::costChanged()` |
| The browser re-renders | `assets/turbo/live_render.js`, a custom Turbo Stream action: `getComponent(element).render()`, one render at a time per component, signals arriving meanwhile merged into one follow-up render |

Who signals what: the turn handler (start, every 200 ms of text, each announced call → `turn-…`; each model call →
`turn-…`, `context-status`, `files-button`, `file-manager`; end → `conversation`, `files-button`, `file-manager`,
`context-status`, `conversation-list`), `CompactionLiveListener` (`conversation`, `turn-…`), `TurnQueuePublisher`
(`turn-…` of the turn taken and of each waiting one), `OrphanTurnReaper` (`conversation`). The worker side is in
[`worker.md`](worker.md).

Mercure replays nothing published before the page subscribed or during a cut: `live_render.js` watches the `connected`
attribute of `<turbo-mercure-stream-source>` and re-renders every id `LivePublisher` signals once when it appears
(on a fresh page only if a `turn-…` element is shown; always on a reconnection or a page restored from Turbo's cache).

## Stimulus controllers and plain modules

A hand-written controller exists only where no Live, Turbo or Bootstrap mechanism does the job.

| File | What it does, and why it exists |
|---|---|
| `csrf_protection_controller.js` | Symfony recipe: double-submit cookie for stateless CSRF |
| `panels_controller.js` | Folds the conversations column (from xl), writes the `chat_panels` cookie; the layout reads it so a folded panel renders folded with no flash |
| `follow_controller.js` | Keeps the end of the thread in view under the docked composer (`ResizeObserver`; scrolling up stops it, a send resumes it), without going past the first question waiting for an answer (`data-follow-stop`, see `../rendering.md`); keeps `--composer-dock-height` and `--chat-header-height` on `<html>` (scroll padding); sets `html.site-nav-away` once the site's navbar is out of view (`IntersectionObserver`), which shows the menu button in the floating header, and takes `navbar-expand-xl` off the navbar meanwhile (its menu becomes a drawer from xl too); sets `history.scrollRestoration = 'manual'` so a reload of `#latest` starts at the end (or at that question). No built-in way pins a page to its end |
| `submit_shortcut_controller.js` | Ctrl/Cmd+Enter submits the message form (wired in `App\Form\MessageType`), nothing while the send button is disabled (a request, a turn) nor for a held key; focuses an `autofocus` text area a re-render put back |
| `stop_shortcut_controller.js` | Escape anywhere clicks the composer's Stop, except while a drawer, dialog or dropdown is open (`body.modal-open`, `[aria-modal="true"]`, `.show`) or the key was already handled |
| `attachments_controller.js` | Shows the files chosen in the composer's hidden input as chips, an eye on those the model will see; takes the input back from Live once a request carries its files (Live would send them again with every later request and empty the input), so they stay chosen until a send succeeds or one of them is refused (`keep`); on a `data-skip-morph` element |
| `file_drop_controller.js` | Makes the file manager's modal and the `/files` and `/admin/library` cards a drop zone; a drop fills `input.file-pick-input` and fires `input` then `change`, as a choice does |
| `clipboard_controller.js` | Copies a value (Clipboard API, secure context only), shows `copied` / `copy-failed` for 1.5 s with its tooltip and a `role="status"`; without a secure context sets `html[data-clipboard="none"]` and CSS hides the copy buttons |
| `microphone_controller.js` | Records a question and the wake word; see [`../voice.md`](../voice.md) |
| `speech_controller.js` | Reads an answer aloud in chunks; see [`../voice.md`](../voice.md) |
| `math_controller.js`, `diagram_controller.js`, `scene_controller.js` | Draw ```math, ```mermaid and ```scene blocks once a bubble is final (lazy: `/* stimulusFetch: 'lazy' */`); see [`../rendering.md`](../rendering.md) |
| `assets/turbo/live_render.js` | The Mercure → Live bridge (above) |
| `assets/turbo/confirm.js` | `data-turbo-confirm` through the Bootstrap modal `#confirm-modal` (`base.html.twig`), set as `Turbo.config.forms.confirm`; resolves once the modal is hidden, gives the focus back to the submitter |
| `assets/bootstrap/tooltips.js` | One delegated Bootstrap `Tooltip` on `<html>` for `[data-bs-toggle="tooltip"]`, only where the device hovers; `data-tooltip-tap` elements also show theirs on a tap (hidden after 4 s); disposes tooltips whose element left the DOM; `setTooltip(element, text)`, `showTooltip()`; line breaks with `data-bs-custom-class="tooltip-lines"` |
| `assets/bootstrap/overlays.js` | Hides open offcanvases and modals on `turbo:visit` and strips their leftovers before Turbo's cache snapshot, so a drawer never comes back frozen after Back |
| `assets/bootstrap/dropdowns.js` | A dropdown closed by choosing an item gives the focus back to its toggle (Bootstrap does it on Escape only) |
| `assets/bootstrap/enlarge.js` | The shared full-screen `#enlarge-modal` (`chat/layout.html.twig`) for diagrams, figures, maps, images and scenes: the picture itself is the toggle (`button.markdown-enlarge`, `data-enlarge`) |
| `assets/live/focus.js` | Puts the focus back after a Live re-render or a Turbo visit took it away (below) |
| `assets/answer/pending.js` | Shared by the drawing controllers: a block that cannot be drawn keeps its skeleton with a message |

### Focus after a re-render (`assets/live/focus.js`)

Two attributes, declared in templates:

- `data-focus-after-render="<id> [<id>…]"` on a control or a container: if the focus was there and is lost, give it to
  the first of these ids still in the component. A button that stays after its action names itself (browsers blur a
  button while `data-loading` disables it).
- `data-focus-invalid` on a component's root: after a 422, focus its first `[aria-invalid="true"]`.

Nothing moves unless the focus was inside the component when the request started and is now on `<body>`, or still on
a node that no longer declares its targets (Live reuses nodes by position). On `turbo:load` it also handles Turbo's
focus on the anchor of a visit: the empty `#latest` span names the text area (`message_text_{sent}`).

## Assets

- **AssetMapper + importmap**, no Node build: `bin/console importmap:require <package>` adds a package to
  `importmap.php` and `assets/vendor/`. Bootstrap, Popper, Turbo, Stimulus, KaTeX, three.js and the 26 Bootswatch
  stylesheets come from there. No polyfill (`importmap_polyfill: false` in `config/packages/asset_mapper.yaml`): import
  maps are widely available, and es-module-shims would need an inline script and another origin.
- **`assets/lib/`** holds vendor files copied by hand, outside the import map: Mermaid's single-file build
  (`mermaid-13.0.0/`, loaded as a classic `<script>` only when a diagram is drawn) and the wake word's
  `micro-wakeword4j` (WebAssembly) with its models. Never edited; left out of the script guards
  (`EverythingThroughBootstrapTest`, `ReadableButtonsTest`). See `../technical-debt.md` for why Mermaid is not in the
  import map.
- AssetMapper's files (`/assets/…`) carry no CSP (`App\Security\NotAnAsset`, as Caddy serves them in production): the
  wake word's worker runs under its own script's policy.
- **AssetMapper caches compiled assets per file**, not per compiler: after changing a compiler
  (`GoogleFontsImportRemover`), remove `var/cache/dev/asset_mapper` and `var/cache/test/asset_mapper` (a full
  `cache:clear` would crash a running turn).
- **Early Hints**: `App\EventListener\EarlyHintsListener` sends a `103` on page navigations only (`GET` with
  `Sec-Fetch-Dest: document`) through Symfony's `sendEarlyHints()`, announcing exactly the stylesheets `<head>` links:
  the theme's (with their `media`) and those `importmap('app')` preloads, with the same URLs. Never a module:
  preloaded before the import map, it loads its imports without their version (404) and Firefox refuses the map. It
  removes `Link` from the final response (PHP copies the 103's headers). A new stylesheet in `base.html.twig` must be
  announced there too. Browsers read a 103 over HTTP/2 and HTTP/3 only. Tests: `EarlyHintsListenerTest`,
  `EarlyHintsServerTest`.

## Themes: Bootstrap and Bootswatch

- An account picks its theme in "My preferences" (`User::$theme`, `#[Assert\Choice(choices: Themes::ALL)]`): the
  default (null, also for visitors) or one of 26 Bootswatch 5.3 themes, each a whole Bootstrap stylesheet
  (`assets/vendor/bootswatch/dist/<theme>/bootstrap.min.css`; a new theme also needs its `importmap:require`).
- **The default follows the system**: Flatly in light mode, Darkly in dark mode (`Themes::DEFAULT_LIGHT`,
  `DEFAULT_DARK`). `Themes::stylesheets(null)` links both with `media="(prefers-color-scheme: …)"`. Bootstrap's mode is
  an attribute, so one inline script in the head (with the CSP nonce, only for the default) sets `data-bs-theme` on
  `<html>` and on every `[data-theme-follows-system]` before the first paint, on `turbo:before-render` and on the
  media query's `change`.
- **Colour mode**: an account with a theme gets `<html data-bs-theme="{{ theme_color_mode() }}">` from the server. The
  7 dark themes (`Themes::DARK`: Cyborg, Darkly, Quartz, Slate, Solar, Superhero, Vapor) are built for Bootstrap's dark
  mode and are shown in it; the others are light. The navbar repeats the mode (`<nav data-bs-theme>`): a theme may
  compile `.navbar` links for a light bar. `<meta name="color-scheme">` carries the mode (`light dark` for the default).
  `ThemesTest` checks `Themes::DARK` against each stylesheet.
- `base.html.twig` links `theme_stylesheets()` (`App\Twig\ThemeExtension`) **before** `importmap('app')`, so `app.css`
  builds on the theme, with `data-turbo-track="reload"`: a theme change loads the whole page (a Turbo head merge would
  put the new theme after `app.css`).
- **Themes are vendor files**, never patched nor overridden; our markup and CSS adapt. Known theme traits left as they
  are: white fields in Cyborg, Darkly, Slate and Superhero (`.form-control` compiled with `#fff`), low-contrast primary
  buttons in a few light themes.
- **`GoogleFontsImportRemover`** (`src/Theme/`, an AssetMapper compiler) removes the `@import url(https://fonts.googleapis.com/…)`
  that 20 themes start with, when the asset is served or compiled; every theme names system fonts as fallback. The
  import ends at its closing parenthesis, never at the first `;` (the URL holds semicolons). `GoogleFontsImportRemoverTest`
  checks all 26 themes.
- **Our own colours stay readable in every theme**:
  - `.btn-quiet` (`app.css`) replaces `btn-outline-secondary`: it sets Bootstrap's button variables from the mode's
    own colours and its `color` explicitly. `.btn-quiet-primary` / `-danger` / `-success` replace the coloured
    outlines (text and border in `--bs-*-text-emphasis`). `btn-outline-*` is forbidden (`ReadableButtonsTest`): a main
    action is `btn-primary`, a secondary one `.btn-quiet`.
  - Coloured text uses `text-danger-emphasis`, `-success-`, `-warning-` (mode-aware), never `text-danger` & co;
    spinners use `text-body-secondary`.
  - Focus rings of our own controls in `rgba(var(--bs-emphasis-color-rgb), .5)`; the question bubble in
    `--bs-primary-text-emphasis` on `--bs-primary-bg-subtle`; code highlighting `--hl-*` tuned for 4.5:1 on
    `--bs-secondary-bg`.
  - `@media (forced-colors: active)` for our own elements only (bubbles framed in `CanvasText`, rings in `Highlight`).
  - The composer's text area is our own frame: `.composer textarea.form-control` stays transparent where a theme draws
    `.form-control` white.

## Everything through Bootstrap

Nothing the browser draws itself, which no theme reaches. `EverythingThroughBootstrapTest` guards templates and
scripts.

| Never | Instead |
|---|---|
| `confirm()`, `alert()`, `prompt()` | `data-turbo-confirm` on the form, asked in the Bootstrap modal of `assets/turbo/confirm.js` |
| Browser validation bubbles | Every Symfony form gets `novalidate` (`App\Form\Extension\NoBrowserValidationExtension`); hand-written forms carry it themselves (login, `ConnectorList`, `VoiceConnectorList`, `EvalLauncher`). Fields keep `required`; the server refuses with `is-invalid` + `invalid-feedback` or the component's alert |
| A `title` attribute | `data-bs-toggle="tooltip" data-bs-title="…"` (`assets/bootstrap/tooltips.js`), `setTooltip()` from JS; Markdown link titles too (`TooltipTitlesExtension`, `ImageLinkRenderer`). An element that is already a `data-bs-toggle` (offcanvas…) gets no tooltip: its text names it |
| A native `<select>` in our own frames | A Bootstrap dropdown (the composer's model choice) |

`App\Form\Extension\NulByteRemovalExtension` strips NUL bytes from submitted forms (PostgreSQL's `jsonb` refuses them).

## Icons

- `ux_icon('bi:<name>')` in templates, `IconRendererInterface::renderIcon()` in PHP (`ImageLinkRenderer`,
  `ProfileType`). Imported once into `assets/icons/bi/` (`bin/console ux:icons:import bi:<name>`, committed), never
  fetched at runtime in any environment (`iconify.on_demand: false`, `config/packages/ux_icons.yaml`).
- Decorative (`aria-hidden`, set by ux-icons) next to a visible or visually hidden name; `currentColor`; class `bi`
  (set for the set; repeat it when passing a class: `{class: 'bi me-2'}`); sized in `em` (default `1em`) or `rem`,
  never pixels. No hand-copied `<svg>`, no emoji or CSS shape for a control. A `bi:` name is written whole, never built
  by concatenation (the lock and the cache warmer find them by text).
- Icons rendered from PHP are warmed with the template ones by `App\Twig\CodeIconFinder` (an `IconFinderInterface`).
- A **replaced** icon (`ux:icons:import --force`, an edited SVG) shows only after `cache:clear` (ux-icons caches each
  rendered icon in `cache.system`): follow the order in `AGENTS.md`, "Traps". A new icon needs nothing.
- `IconsTest` guards it (no `<svg` in templates, every name locked, no Iconify fetch, no pixel size).

## Mobile-first layout

- **Base styles are for a phone**; `min-width` queries enhance (Bootstrap's sm 576, md 768, lg 992, xl 1200). Never a
  `max-width` override.
- **Touch**: under `@media (pointer: coarse)` controls grow to 44 px (composer buttons, menus, admin links, the file
  manager's "⋮"), small ones to 24 px (a bubble's "$", copy and speaker); every field is 16 px, below which iOS Safari
  zooms on focus. Nothing is shown on hover only.
- **Viewport**: `interactive-widget=resizes-content` (the on-screen keyboard shrinks the page, the docked composer
  stays above it); heights in `svh`/`dvh`, never `vh`. A long word wraps in a bubble (`overflow-wrap: break-word`,
  `anywhere` on links and code), so 375 px never scrolls sideways.
- **A wide table scrolls inside `.table-responsive position-relative`**, never the page: without the positioned
  ancestor, a visually hidden text in a cell escapes the scroll container and widens the page. `ScrollContainersTest`
  guards templates and `src/`.
- **Long threads**: every bubble of `#thread` but the last two turns has `content-visibility: auto` and
  `contain-intrinsic-size: auto none auto 300px`.

### Site menu and drawers

- **Menu** (`base.html.twig`, signed in only): `navbar-expand-xl` with an `offcanvas offcanvas-end` (`#nav`): a
  hamburger drawer below xl (titled with the account's address), a horizontal bar from xl (a drawer there too on a
  conversation page once the bar has scrolled away, see "Floating header"). Entries, each an icon and
  its text: My files (`bi:folder2-open`, `/files`), My preferences (`bi:sliders`, `/profile`), Administration
  (`bi:shield-lock`, `ROLE_ADMIN`, a plain link to `/admin`, current on every `admin*` route), Log out
  (`bi:box-arrow-right`, a POST form with `data-turbo="false"`).
  Language and theme are preferences, not menu entries; a visitor's language is chosen by links under the login form
  (`app_locale`, `LocaleController`).
- **Conversations** (`bi:chat-left-text`, opens the `#conversations` drawer) stays in the bar at every width, outside
  `#nav`: never only behind the hamburger.
- **Conversations drawer** on every page (block `conversations_drawer`: `offcanvas offcanvas-start .chat-drawer` with
  `ConversationList`); the conversation pages replace it with their own panel (same id `conversations`) and hide the
  bar's button from xl (block `conversations_nav_class`). Drawer width `min(22rem, 85vw)` (`--bs-offcanvas-width`).
- Drawers and dialogs use Bootstrap's data API (`data-bs-toggle="offcanvas"`), no Stimulus. Drawer header:
  `chat/_drawer_header.html.twig`.
- **Skip link and landmarks**: `base.html.twig` starts with a `visually-hidden-focusable` link to `#content`
  (`data-turbo="false"`); `<main id="content">`, or the middle column on conversation pages (`chat/layout.html.twig`
  empties the block `main_id`). The main `<nav>` is named.

## The conversation page

No home page: `/` (`HomeController`, `chat/new.html.twig`) is a new conversation, stored only at its first message;
`/conversations/{id}` (`chat/show.html.twig`) an existing one. Both extend `chat/layout.html.twig`: the conversations
panel on the left, the conversation in the middle (block `chat_main`), modals in block `chat_modals` (outside the
drawers: an offcanvas's transform would hold them). There is no right panel. The thread, the unavailable model's
warning and the composer are 48 rem at most, centred.

### Conversations panel

- An `offcanvas-xl offcanvas-start` (`.chat-panel`): a drawer below 1200 px, a column from xl. Drawer and column are one
  floating card framed like the composer (border, 1 rem corners, shadow, `.5rem` from the window's edges as a drawer);
  from xl, Bootstrap forces an `offcanvas-xl`'s background transparent with `!important`, so the card's background is a
  `background-image`.
- **Folding** (from xl only, the rules sit in the xl query): two buttons (`chat/_panel_toggle.html.twig`), one at the
  top of the open panel, one at the start of the floating header shown only while folded; `panels_controller.js`
  toggles `.folded` and writes the cookie `chat_panels` (`left`, a year, `SameSite=Lax`), read by the layout to render
  already folded. Never a Bootstrap display utility (`d-flex`…) on `.chat-panel-body`: it is `!important` and beats
  the layout's rules (`FrontTest` guards it).
- `ConversationList`: "New conversation" (`btn-quiet`, `bi:pencil-square`), then the conversations, latest first,
  the open one with `aria-current`, each with its date (`natural_date`, `App\Twig\NaturalDateExtension`: "today at
  14:12", "yesterday at 18:05", a weekday, a date; never "5 minutes ago", which goes stale between renders) and a
  compact `DeleteButton` always visible. Each link ends in `#latest`, so Turbo opens the conversation at its end.
- **Search**: a `<search>` pill above the list (`data-model="debounce(300)|query"`, visually hidden label); Escape →
  `clear` with `:prevent`, listened to on `<search>`, **never on the field** (an action on an element with `data-model`
  makes Live skip that model's renders until a `change` event). Results come from `ConversationSearch` (title, excerpt
  with `<mark>`, date), their count in `#conversation-search-status` (`role="status"`); a result opens on
  `#message-<id>`.

### Floating header

`chat/_model.html.twig` (`#conversation-model.chat-header`): sticky at the top, a direct child of `ConversationView`'s
root (a sticky element sticks within its parent); the site's navbar scrolls away. One row:

1. the fold button (once the panel is folded);
2. the title with its pencil and bin (`ConversationTitle`, `DeleteButton` `compact` with `icon`), tight against it;
   the title is cut with "…" (`text-truncate`, `min-width: 0`);
3. the model: its name from md, below md a chip icon (`bi:cpu`, `.chat-header-chip`) whose tooltip shows on a tap
   too (`data-tooltip-tap`);
4. once the navbar has scrolled out (`html.site-nav-away`, on `<html>` so a re-render of the header keeps it), the
   conversations (below xl only) and the site's menu (every width) buttons (`.chat-header-menu`, `bi:chat-left-text`
   and `bi:list`). The navbar loses `navbar-expand-xl` meanwhile, so from xl too `#nav` is the drawer that button opens;
5. "Files" (`FilesButton`, `.chat-files`, pushed to the end): an icon and its count, the word from md.

Frosted glass: a `::before` with `backdrop-filter: blur(1rem)` over 50 % of `--bs-tertiary-bg`, never on the element
itself (it would become the containing block of its fixed descendants); opaque where `backdrop-filter` is unsupported,
`Canvas` in forced colours. Its height is kept in `--chat-header-height`, the page's `scroll-padding-top`; its own
controls cancel it (`scroll-margin-top`), else a drawer giving the focus back to its button scrolls the page up. The
unavailable model's warning (`#model-unavailable`) sits under it.

### The composer

`chat/_message_form.html.twig`, shared by `NewConversation` and `ConversationView`: one framed box (`.composer`, a CSS
grid) with the text area on top, the attachment chips, then attach (`bi:paperclip`, the label of a visually hidden
file input), the model choice, "Context", microphone, Stop and send (`bi:arrow-up`, tooltip "Send (Ctrl+Enter)"). The
`<form>` is `display: contents`, so its fields are grid items while the file input stays outside it (a file input
inside a `<form data-model="*">` would become a model).

- **Docked** on the conversation page (`.composer-dock`, `position: sticky; bottom: 0`, frosted like the header).
  From xl the page's columns are flex columns filling the window, so a short thread still leaves the composer at the
  bottom; no computed `100vh - navbar` height. `html:has(.composer-dock)` gets a `scroll-padding-bottom` of
  `--composer-dock-height`, so focus and find-in-page matches are not hidden under it, and none
  while the focus is in the dock itself (`:has(.composer-dock :focus)`), else focusing the text area scrolls the page
  down to its caret.
- **Text area**: grows with its text where `field-sizing: content` is supported (`resize: none` only under that
  `@supports`), `rows="3"` and `resize: vertical` elsewhere. The box gets the focus outline
  (`.composer:has(textarea:focus-visible)`). A visually hidden label (`chat.message`); the field's id changes after each
  send (`message_text_{sent}`) because Live keeps the value of the focused field.
- **Model choice**: the `connector` field stays a non-expanded `ChoiceType` (`MessageType`), rendered as a Bootstrap
  `dropup` (`.composer-agent`): a toggle `#message_connector` (`bi:cpu` + the name) and `button.dropdown-item`s with
  `data-action="live#update" data-model="message[connector]" data-value="<key>"`. The chosen item is `.active` +
  `aria-current="true"` with `bi:check2`. A single available model is no choice: its name as quiet text
  (`data#message_connector.composer-agent-name`), nothing focusable. Shown on `/`, and on a conversation whose model is
  no longer available.
- **Context** (`ContextButton`, none on `/`): a pill with a ring filled as the context is (`.context-ring`: a
  `conic-gradient` cut by a `mask`, `.over` past the compaction threshold) and its percentage. A Bootstrap dropup, not a
  tooltip (too long, no hover on a phone): `data-bs-auto-close="outside"`, a `#context-panel` of text (not an ARIA
  menu) with sections Context, This conversation (only with a cost: tokens, minutes of oven, real price), Your share
  this month. The composer is raised above the header while it is open.
- **Busy badge**: `.composer-status` (`role="status"`, always rendered, never `display: none`) shows "thinking" while a
  turn is active, "Stopping…" while a stopped turn has not ended; idle it is visually hidden and holds how the last
  turn ended, so the end of a turn is announced.
- **One turn at a time**: while busy, the text area, the files and the microphone stay usable and only sending is
  refused. The send button is `disabled` (so is Ctrl+Enter), **without `data-loading`**: Live's `addAttribute(disabled)`
  would enable it again at the end of any request. A question spoken into the microphone stays in the text area instead
  of being sent. The conversation's other pages (another tab, a phone) are told of each send (`MessageSender`, a signal
  to `#conversation`) and block theirs too. A page that does not know yet is refused by the server (`chat.busy`), its
  text and files kept.
- **Stop**: while busy, a round `.composer-stop` (`bi:stop-fill`) calls `ConversationView::stop()`; Escape anywhere
  clicks it. A stopped turn ends with a quiet note (`chat.stopped`, never red).
- **Errors**: a refused message renders `form_errors()` under the field, which gets `aria-invalid` and
  `aria-describedby` only while there is one. Why the last send sent nothing (`MessageSender::refusal()`: the text
  `chat.<refusal>`; refused attachments) goes into `.composer-feedback`, a `role="status"` always rendered.
- **Validation only when sent**: `resetForm()` keeps `ComponentWithFormTrait`'s "validated" flag, and Live marks a
  field validated on any change event; `ConversationView::send()` clears `isValidated`/`validatedFields` and
  `validateOnlyWhenSent()` (`#[PreReRender]`) clears `validatedFields` while the form is not validated, or the next
  worker signal would flag the emptied text area blank.

### The thread

- One bubble per turn whatever the model: an assistant message's text is always an entry **before** its tool rows;
  no model text is hidden or told apart from another. A text right before command rows is set in
  (`.chat-text:has(+ .chat-commands, + .chat-tool)`); the others carry a pastel bar on the left. A `run_command` call is
  shown as a ```bash block (`App\Twig\ShellCommandExtension`, filters `shell_command` and `code_fence`).
- Every bubble starts with a visually hidden `h2` (`chat/_speaker.html.twig`: "You" / "Ernest"), so a screen reader
  knows who speaks and can jump between bubbles.
- **Per-bubble controls** (stored bubbles only, not a running turn): copy (`chat/_copy.html.twig`; copies
  `TranscriptEntry::markdown()`, built on the server, without commands nor notes; three icons shown by class
  `copied` / `copy-failed`, never the colour alone), the speaker (`chat/_listen.html.twig`, see `../voice.md`), the
  "$" (`chat/_usage.html.twig`, a `<details>` that unfolds tokens, minutes of oven and real price on a tap; only when
  `Usage::hasCost()`, so never for a local model).
- **Message ids** (`app.message_ids`, on in the test environment only): an "i" per stored bubble and tool call whose
  tooltip is the stored message's id; a click copies it.
- Every `.markdown` container is `data-turbo-prefetch="false"` (`_part`, `_answer`, `_question`, `_tool`,
  `_compaction`): Turbo prefetches same-origin links on hover, and a link written by the model could trigger a paid
  call (for example the admin's voice sample). A new container rendering Markdown needs it too.

### Pending blocks (skeletons while writing)

While a turn runs, its texts (`TurnAnswer`, and `chat/_part` with `running`) go through `TextSegments::whileWriting()`
(Twig `writing_segments()`, `chat/_segments.html.twig` with `writing: true`): every top-level block of a known
language, closed or not, is a pending segment, never read (no map drawn, no database queried at each re-render). In a
final answer, `TextSegments::of()` keeps the closed browser-drawn blocks pending until their controller draws them.

- A pending segment is `chat/_pending_block.html.twig`: a Bootstrap skeleton (`placeholder-glow`, a `.ratio` with
  `--bs-aspect-ratio`, `.placeholder-lg` lines) **about the size of the block**, from `AnswerBlock::placeholder()` (a
  `Placeholder`: ratio, lines, maximum width, estimated per type from the code so far), so the bubble grows once
  instead of at every line.
- It is `aria-busy` and named by a visually hidden indeterminate `<progress>` (`chat.pending.*`); the skeleton itself
  is `aria-hidden`.
- The model's text is never hidden: the code is under "Show the code", a `<details>` styled as `btn btn-sm btn-quiet`,
  that stays open across re-renders (ids `<language>-writing-<part's place>-<segment>`).
- Bootstrap's glow ignores `prefers-reduced-motion`: our CSS slows it there.
- A block the browser cannot draw keeps its skeleton, still and faint, with `chat.pending.failed` over it
  (`assets/answer/pending.js`): no jump.
- A new block type needs its `placeholder()` and a `chat.pending.<name>` translation; the full checklist is in
  `../rendering.md`.

## "My preferences" and the administration

Both use `templates/layout/sections.html.twig`: a sections menu, its drawer and the content column (block
`section_body`). A layout extending it sets `sections` (key → route, label, icon, optional badge), `sections_id` and
`sections_title`, outside its blocks; each page sets `section`.

- **The menu**: `nav.offcanvas-lg.offcanvas-start` with `nav nav-pills flex-column`. Below lg a drawer
  (`.sections-nav`, `min(22rem, 85vw)`) opened by `.sections-nav-toggle` (`btn-quiet`, `bi:list`, "Administration ·
  <section>", `d-lg-none`); from lg a sticky 14 rem column (`.sections-layout`, a grid). The current section is
  `active` + `fw-semibold` + `aria-current="page"` on its own page, `"true"` on a sub-page. The content
  (`.sections-content`) has `min-width: 0` so a wide table scrolls in its own wrapper.
- **"My preferences"** (`templates/profile/layout.html.twig`, `nav#profile-nav`): General `/profile` (`bi:sliders`,
  `ProfileForm`) and Password `/profile/password` (`bi:key`, `PasswordForm`).
- **Administration** (`templates/admin/layout.html.twig`, one URL per section, `/admin` redirects to Users):

| Section | Route | Icon |
|---|---|---|
| Users | `/admin/users` | `bi:people` |
| Connectors | `/admin/connectors` | `bi:cpu` |
| Voice | `/admin/voice` | `bi:mic-fill` |
| OpenRouter | `/admin/openrouter` | `bi:cloud` |
| Token quotas | `/admin/quotas` | `bi:pie-chart` |
| System prompt | `/admin/system-prompt` | `bi:chat-left-text` |
| Library | `/admin/library` | `bi:book` |
| Evals | `/admin/evals` | `bi:clipboard-check` |
| Failures | `/admin/failures` | `bi:exclamation-triangle` |

  A sub-page (an account's form or conversations, a series' results, a connector's prompt) names its parent section.
  An entry's badge is a 4th element `{count, label}`: a pill after the label when the count is above 0, the figure
  `aria-hidden` and `label` (a translation key given `{count}`) visually hidden. Failures uses it
  (`failed_message_count()`, `App\Twig\FailedMessagesExtension`, one COUNT on admin pages only). Failures lists the
  `failed` transport's messages (`Messenger\FailedMessages`), never their content, and only deletes them.
- **Admin forms** (also the two preference forms): `{% form_theme form 'form/admin_layout.html.twig' %}`, Bootstrap's
  horizontal layout: `col-md-4 col-form-label-sm` labels on the left from md, `col-md-8` small fields
  (`form-control-sm`, `form-select-sm`), one `.admin-form` card (48 rem at most), never floating labels. Below md the
  label is above its field. Hand-written forms use the same classes (`.row > label.col-md-4.col-form-label.col-form-label-sm
  + .col-md-8`; a group of checkboxes is a `fieldset.row` with its `legend` in the label column). Buttons under the
  fields' column (`.col-md-8.offset-md-4`), primary first. Help texts stay visible.
- Dollar amounts outside the "$": macro `usd()` (`chat/_macros.html.twig`).
- Guarded by `FrontTest::testTheAdministrationHasASectionMenu` and `FrontTest::testMyPreferencesHaveASectionsMenu`.

## Accessibility conventions

- **Live regions are always rendered** (`role="status"`, emptied, never inserted with their text nor `display: none`):
  the composer's badge and feedback, `#files-result`, `#conversation-search-status`, a copy's status.
- **Hand-written forms**: what an action answers goes into an always-rendered `role="status"`; the field concerned gets
  `aria-invalid` and `aria-describedby` only while there is an error.
- **Repeated buttons say which item they act on** (`aria-describedby` to the item's name, or a `label` naming it);
  empty action headers hold a visually hidden "Actions"; a yes/no icon is read as words (`admin/_yes_no.html.twig`).
- **A link that opens a new tab says so**: `target="_blank"` with `rel="noopener"` and a visually hidden
  `{{ 'link.new_tab'|trans }}` inside the link (`NewTabLinksTest`).
- State is never the colour alone (a check icon, `fw-semibold`, a ring).

## Translations

| Domain | Files | Content |
|---|---|---|
| `messages` | `translations/messages+intl-icu.{en,fr}.xlf` | Interface text, flashes (`addFlash('success', 'conversation.deleted')`), model labels |
| `prompts` | `translations/prompts+intl-icu.{en,fr}.xlf` | Model-facing text (see [`../system-prompt.md`](../system-prompt.md)) |
| `validators` | `translations/validators.{en,fr}.xlf` | Constraint messages |
| `evals` | `translations/evals.*` | The evals' vocabulary (see [`../evals.md`](../evals.md)) |

- Templates use keys only: `{{ 'chat.message'|trans }}`; no hard-coded user-facing string in a template, a form or a
  flash.
- ICU MessageFormat (`+intl-icu`). ICU cannot test an empty string: pass an explicit selector (`has_previous: yes|no`).
- Locales `en` (default, fallback) and `fr`. A visitor's comes from `Accept-Language` or the links under the login
  form; a signed-in account's from its preferences (`UserLocaleListener`). Text rendered for the worker's turn uses the
  owner's locale (`LocaleSwitcher::runWithLocale`).
- `composer lint` fails on a key missing in en or fr, and runs `lint:xliff translations`.

## Modern Web Guidance workflow

Every front change is checked against the Modern Web Guidance guides (rule in `AGENTS.md`, "Working method"):

```bash
npx -y modern-web-guidance@latest search "<pattern>"     # e.g. "dropdown menu", "dark mode", "toggletip"
npx -y modern-web-guidance@latest retrieve <guide-id>    # read the guide, then the discipline ones
```

Retrieve the guides of the pattern touched and of its discipline (`accessibility`, `forms`, `color`, `performance`,
`security`…) before coding, then check the change against them. What the project's rules forbid (a native dialog, a
`title`, a patched theme, a hand-written controller where Live suffices) is set aside, never half-applied; a defect of
Bootstrap, a theme or another library that we could only fix by patching it is out of scope. `legacy-scan` skips
`.twig`: copy the rendered templates as `.html` to scan them.

## Traps

- **Stateless CSRF**: token ids `submit`, `authenticate`, `logout`, `switch-locale` (`config/packages/csrf.yaml`). A
  hand-written hidden field for one of them **must** carry `data-controller="csrf-protection"`, or the next submissions
  fail. Live actions are protected by Live itself: the message form has `csrf_protection: false`.
- **Every Live request is a new HTTP request** run as a controller: `#[IsGranted]` on admin components
  (`AdminComponentsAccessTest`), `ConversationAccess` in `#[PostHydrate]` on conversation components.
- **A file input inside a `<form data-model="*">` becomes a model** and the action fails: the attachments input sits
  after `</form>`, the send button points at the form with `form="…"`.
- **Live keeps the value of the focused field** on a re-render: a field to empty after an action gets a new id
  (`files-input-{uploads}`, `message_text_{sent}`).
- **Live morphs the DOM**: an element changed by JS goes in a `data-skip-morph` wrapper (replaced whole on each
  re-render) or `data-live-ignore` (kept); an explicit `id` on a component (`<twig:Turn id=…>`) replaces the generated
  one, and the worker's signals target it.
- **Live's morphing reuses nodes by position**: a button removed by a re-render may become the next one (Stop's node
  becomes the send button, focus included). A control that must not be matched to another needs an id; page links of a
  paginated table carry ids for that reason.
- **A Bootstrap state changed by JS survives a Live re-render only if morphing keeps the node**: an open dropdown, the
  selected tab of `SystemPromptForm`. A flag that JS sets must live on `<html>` (`data-clipboard`, `data-microphone`,
  `site-nav-away`): a `hidden` attribute removed by a controller comes back with the next re-render.
- **The worker renders no HTML**: templates never run without a request.
- **Ollama tool call ids restart at 0**: element ids come from the `ToolCall` object (`WeakMap` in `LivePublisher`),
  never from the call id.
- **One Mercure cookie for every tab**: never grant only the page's topic, or a second tab on another conversation cuts
  the first one's updates once it reconnects (no error, nothing received). Topics are URLs because `urlpattern`
  matches URLs.
- **A background tab does not apply Turbo Streams** until shown again (Turbo waits for an animation frame). When
  testing in a browser, keep the tab in front; a hidden browser window renders no Turbo visit and does not scroll.
- **Turbo focuses the anchor of a visit** (`tabindex="-1"` set, focused, removed: the focus ends on `<body>`), after
  `autofocus`; a full load with a fragment ignores `autofocus` too. An anchor that is only a scroll target names where
  the focus goes (`data-focus-after-render`).
- **Never anchor a link on a sticky element**: the browser scrolls to its static position at best; hence `#latest`, an
  empty span after the composer. When measuring scrolls in a browser, pass `behavior: 'instant'`: Bootstrap turns
  `scroll-behavior: smooth` on.
- **An open drawer or modal must never reach Turbo's cache** (`assets/bootstrap/overlays.js`): after Back it would
  have no Bootstrap instance, and neither its cross nor Escape would work.
- **`strict_variables` is on in test**: an undefined variable in a template fails the tests (use `?? null`).
- **A Bootstrap display utility is `!important`**: never on an element whose display the layout's media queries set
  (`.chat-panel-body`); put it on an inner element.
- **AssetMapper caches compiled assets per file** (see "Assets").

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/Controller tests/Theme
docker compose exec -T php bin/console lint:twig templates
docker compose exec -T php bin/console lint:xliff translations
```

Live Components are tested with `InteractsWithLiveComponents` (`createLiveComponent()`, `call()`, `submitForm()`).

Then a real run in a browser (`http://127.0.0.1:8080` in development) with a synthetic `*@example.test` account, at
375, 768 and 1280 px (resize the window; iframes of those widths are refused by `frame-ancestors 'none'`): menu and
drawers, no horizontal scroll (`document.documentElement.scrollWidth`), a first message from `/`, fold the panel and
reload, send, Stop by click and by Escape (Escape with a drawer open stops nothing), reload during a turn, upload and
download a file, no CSP violation in the console. Delete the test data afterwards.
