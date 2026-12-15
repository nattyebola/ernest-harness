/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { failed } from '../answer/pending.js';

/*
 * Draws the Mermaid diagrams of a final answer: Mermaid only, drawn in the browser, fitted to the bubble with "Enlarge"
 * and "Show the code"; a skeleton while the turn runs and until drawn.
 *
 * The server renders each ```mermaid block as code (`pre[data-lang="mermaid"]`, App\Markdown\Block\DiagramBlock) and puts this
 * controller only on a final text that holds one (drawn_in_browser(), chat/_part.html.twig), in a wrapper Live leaves alone.
 * Lazy (stimulusFetch), and Mermaid itself is fetched only when a diagram is drawn: Mermaid's own single-file build
 * (assets/lib/, App\Markdown\Block\DiagramBlock::LIBRARY, debt U0), as a classic script, the URL given by the
 * template (`library` value). Not through the import map: jsDelivr's rebundled ESM gives each diagram type its own copy of
 * Mermaid's configuration, so pies and charts ignored our colors; and that file is not a module (its last line reads a
 * global its own `var` declares). Allowed by the CSP's 'strict-dynamic' (inserted by this trusted module). Each block becomes the figure of
 * chat/_diagram.html.twig: the drawing, then the block itself in a collapse (the drawing's text alternative). A block
 * Mermaid cannot read stays code, with a note above it.
 *
 * The diagram comes from the model, which reads the user's files (prompt injection). securityLevel 'strict': no script,
 * no click handler; but it keeps links, and a label's HTML with its forms, images and data-* attributes (Stimulus,
 * Bootstrap). A drawing leads nowhere: LABELS removes those from the labels, insert() the links Mermaid draws itself.
 *
 * Colors: Mermaid's 'base' theme fed with the Bootstrap theme's own colors, read from the page, so a diagram follows the
 * 26 themes, light or dark (a theme change reloads the page).
 */

/*
 * What Mermaid's own DOMPurify leaves of a label's HTML, before the label is ever put in the page (Mermaid measures it
 * there): no link, form or image, no data-* attribute. `style` is Mermaid's own default, which this replaces.
 */
const LABELS = {
    FORBID_TAGS: ['style', 'a', 'area', 'form', 'button', 'input', 'select', 'textarea', 'img', 'picture', 'audio', 'video', 'svg'],
    // MathML elements take a link too (Firefox follows it), table cells a background image
    FORBID_ATTR: ['href', 'xlink:href', 'background'],
    ALLOW_DATA_ATTR: false,
};

// Every render gets an id of its own: Mermaid scopes the diagram's styles and markers by it
let renders = 0;
// Ids of the "Show the code" collapses
let codes = 0;
// The latest "Enlarge": a slower render asked before it is dropped
let enlarged = 0;
// One render at a time: initialize() is global, and its colors are those of the element being drawn
let queue = Promise.resolve();
// Mermaid, once loaded for the page (the script stays: Turbo visits keep the window)
let library = null;

export default class extends Controller {
    static targets = ['figure', 'failure', 'loading'];
    static values = { library: String };

    async connect() {
        // Connected again (a page restored from Turbo's cache): blocks already drawn, or already said unreadable, stay
        const sources = [...this.element.querySelectorAll('pre[data-lang="mermaid"]')]
            .filter((source) => !source.closest('.markdown-diagram') && !('diagramFailed' in source.dataset));
        for (const source of sources) {
            if (!this.element.isConnected) {
                return;
            }
            await this.draw(source);
        }
    }

    async draw(source) {
        // A top-level block waits in a skeleton of about its size, its code under "Show the code"
        // (chat/_pending_block.html.twig): the drawing takes the skeleton's place; unreadable, the skeleton stays and says so
        const slot = source.closest('[data-answer-pending]') ?? source;
        let svg;
        try {
            ({ svg } = await render(source.textContent, this.element, this.libraryValue));
        } catch {
            if (source.isConnected) {
                source.dataset.diagramFailed = '';
                if (slot === source) {
                    // Nested in a list or a quote: no skeleton, the code under a note
                    source.before(this.failureTarget.content.cloneNode(true));
                } else {
                    failed(slot);
                }
            }

            return;
        }
        if (!source.isConnected) {
            return;
        }

        const figure = this.figureTarget.content.firstElementChild.cloneNode(true);
        const drawing = figure.querySelector('[data-diagram-drawing]');
        insert(drawing, svg);
        name(drawing.querySelector('svg'), drawing.dataset.label);

        // The collapse needs an id for its toggle (Bootstrap's data API keeps aria-expanded)
        const code = figure.querySelector('[data-diagram-code]');
        code.id = `diagram-code-${++codes}`;
        const toggle = figure.querySelector('[data-diagram-code-toggle]');
        toggle.setAttribute('data-bs-target', `#${code.id}`);
        toggle.setAttribute('aria-controls', code.id);

        slot.replaceWith(figure);
        code.append(source);
    }

    /*
     * A click on the drawing, a button: Bootstrap opens #enlarge-modal (data API, after this click handler: it gives
     * the focus back to the drawing on close); a copy is drawn in it at the diagram's
     * own size, the modal's body scrolling both ways.
     */
    async enlarge(event) {
        const figure = event.currentTarget.closest('figure');
        const source = figure?.querySelector('pre[data-lang="mermaid"]');
        const body = document.querySelector('#enlarge-modal [data-enlarge-body]');
        if (!source || !body) {
            return;
        }

        const shown = ++enlarged;
        body.replaceChildren(this.loadingTarget.content.cloneNode(true));
        try {
            const { svg } = await render(source.textContent, this.element, this.libraryValue);
            if (shown !== enlarged) {
                return;
            }
            insert(body, svg);
            const drawing = body.querySelector('svg');
            name(drawing, figure.querySelector('[data-diagram-drawing]')?.dataset.label);
            // Mermaid fits it to its container (width 100%, max-width its own size): here, its own size
            const width = drawing?.viewBox?.baseVal?.width;
            if (width) {
                drawing.setAttribute('width', String(width));
                drawing.style.maxWidth = 'none';
            }
        } catch {
            if (shown === enlarged) {
                body.replaceChildren(this.failureTarget.content.cloneNode(true));
            }
        }
    }
}

function render(code, element, url) {
    const run = queue.then(async () => {
        const mermaid = await load(url);
        mermaid.initialize(settings(element));

        return mermaid.render(`diagram-${++renders}`, code);
    });
    queue = run.catch(() => {});

    return run;
}

/*
 * The only way a drawing enters the page: parsed apart, its links undone, then moved in. A link of a drawing (`click A
 * href "…"`, `link`, a kanban ticket…) never shows its address, where every other link of an answer does
 * (ExternalLinksExtension): a click could send data away. A group takes its place and not its children alone: Mermaid
 * positions a node by the attributes of its link.
 */
function insert(container, svg) {
    const parsed = document.createElement('template');
    parsed.innerHTML = svg;
    for (const link of parsed.content.querySelectorAll('a')) {
        const group = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        for (const attribute of [...link.attributes]) {
            if (!['href', 'target'].includes(attribute.localName)) {
                link.removeAttributeNode(attribute);
                group.setAttributeNode(attribute);
            }
        }
        group.append(...link.childNodes);
        link.replaceWith(group);
    }
    container.replaceChildren(parsed.content);
}

// Mermaid's script, added once to the page; a failed load is tried again by the next diagram
function load(url) {
    library ??= new Promise((resolve, reject) => {
        if (globalThis.mermaid) {
            resolve(globalThis.mermaid);

            return;
        }
        const script = document.createElement('script');
        script.src = url;
        script.addEventListener('load', () => (globalThis.mermaid ? resolve(globalThis.mermaid) : reject(new Error('Mermaid did not load'))));
        script.addEventListener('error', () => reject(new Error('Mermaid did not load')));
        document.head.append(script);
    }).catch((error) => {
        library = null;
        throw error;
    });

    return library;
}

function settings(element) {
    const color = (variable) => resolved(element, `var(${variable})`);
    const background = backgroundOf(element);
    const style = getComputedStyle(element);

    return {
        startOnLoad: false,
        securityLevel: 'strict',
        dompurifyConfig: LABELS,
        // Added to Mermaid's own list: what the diagram's own configuration (`%%{init: …}%%`, front matter) cannot change
        secure: ['dompurifyConfig'],
        // An unreadable diagram throws, and draws no error diagram of Mermaid's own (we keep the code instead)
        suppressErrorRendering: true,
        theme: 'base',
        darkMode: 'dark' === document.documentElement.dataset.bsTheme,
        fontFamily: style.fontFamily,
        themeVariables: {
            fontFamily: style.fontFamily,
            fontSize: style.fontSize,
            background,
            // Boxes: the theme's subtle backgrounds with their emphasis colors, the pair of Bootstrap's alerts
            // (readable at 4.5:1 in every theme, docs/architecture/front.md "Themes")
            primaryColor: color('--bs-primary-bg-subtle'),
            primaryTextColor: color('--bs-primary-text-emphasis'),
            primaryBorderColor: color('--bs-primary-text-emphasis'),
            secondaryColor: color('--bs-success-bg-subtle'),
            secondaryTextColor: color('--bs-success-text-emphasis'),
            secondaryBorderColor: color('--bs-success-text-emphasis'),
            tertiaryColor: color('--bs-secondary-bg'),
            tertiaryTextColor: color('--bs-body-color'),
            tertiaryBorderColor: color('--bs-border-color'),
            noteBkgColor: color('--bs-warning-bg-subtle'),
            noteTextColor: color('--bs-warning-text-emphasis'),
            noteBorderColor: color('--bs-warning-text-emphasis'),
            // Lines and loose text: the bubble's own text color on its background
            lineColor: color('--bs-body-color'),
            textColor: color('--bs-body-color'),
            edgeLabelBackground: background,
            // Charts (pie, xychart): the theme's vivid colors, told apart by their hue
            pie1: color('--bs-primary'),
            pie2: color('--bs-success'),
            pie3: color('--bs-warning'),
            pie4: color('--bs-danger'),
            pie5: color('--bs-info'),
            pie6: color('--bs-secondary'),
            pieSectionTextColor: resolved(element, null, 'text-bg-primary'),
            pieTitleTextColor: color('--bs-body-color'),
            pieLegendTextColor: color('--bs-body-color'),
            pieStrokeColor: background,
            pieOuterStrokeColor: color('--bs-border-color'),
            xyChart: {
                backgroundColor: background,
                titleColor: color('--bs-body-color'),
                xAxisLabelColor: color('--bs-body-color'),
                xAxisTitleColor: color('--bs-body-color'),
                xAxisTickColor: color('--bs-body-color'),
                xAxisLineColor: color('--bs-body-color'),
                yAxisLabelColor: color('--bs-body-color'),
                yAxisTitleColor: color('--bs-body-color'),
                yAxisTickColor: color('--bs-body-color'),
                yAxisLineColor: color('--bs-body-color'),
                // A comma-separated list, which Mermaid splits on its commas: hexadecimal, never `rgb(…)`
                plotColorPalette: ['--bs-primary', '--bs-success', '--bs-warning', '--bs-danger', '--bs-info', '--bs-secondary'].map((variable) => hex(color(variable))).join(', '),
            },
        },
    };
}

// `rgb(r, g, b)` or `rgba(…)` as computed by the browser, written #rrggbb (the alpha dropped)
function hex(rgb) {
    const channels = rgb.match(/\d+(\.\d+)?/g)?.slice(0, 3) ?? ['0', '0', '0'];

    return `#${channels.map((channel) => Math.round(Number(channel)).toString(16).padStart(2, '0')).join('')}`;
}

/*
 * A color as the browser computes it (`rgb(…)`, which Mermaid's color library reads, where a theme variable may hold
 * any CSS color), from a probe in the element: the variables of its color mode. A class instead of a value: what the
 * theme gives that class (`text-bg-primary`: the text it compiled for its primary background).
 */
function resolved(element, value, className = null) {
    const probe = document.createElement('span');
    probe.hidden = true;
    if (className) {
        probe.className = className;
    } else {
        probe.style.color = value;
    }
    element.append(probe);
    const color = getComputedStyle(probe).color;
    probe.remove();

    return color;
}

// The first background actually painted behind the element: the bubble's, else the page's
function backgroundOf(element) {
    for (let node = element; node; node = node.parentElement) {
        const color = getComputedStyle(node).backgroundColor;
        if (color && 'transparent' !== color && !/^rgba\(.*,\s*0\)$/.test(color)) {
            return color;
        }
    }

    return resolved(element, 'var(--bs-body-bg)');
}

/*
 * The drawing is an image with a name (Modern Web Guidance, accessibility: role="img" and a name for a non-decorative
 * SVG); its text alternative is the code under "Show the code". A title the model gave (accTitle) is kept: Mermaid
 * names the SVG by it.
 */
function name(svg, label) {
    if (!svg) {
        return;
    }
    svg.setAttribute('role', 'img');
    if (!svg.hasAttribute('aria-labelledby') && label) {
        svg.setAttribute('aria-label', label);
    }
}
