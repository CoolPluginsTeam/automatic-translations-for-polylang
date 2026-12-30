/**
 * The page widgets of Google and Yandex, run on the lines of a job.
 *
 * The lines are taken apart (`line.js`), so no placeholder or tag reaches a widget: every piece of text goes into its own cell of a
 * hidden container, the widget translates the cells, and every cell is read back. A cell that the widget did not touch is NOT sent as
 * a translation: it comes back as missing, so the server lists it as a warning and never saves the source text silently.
 *
 * An adapter (`google.js`, `yandex.js`) knows its widget and has: `mode` (the glossary mode of `line.js`), `prepare(from, to)`,
 * `run(cells, { from, to, isStopped })` that translates the cells that `renderCells()` made and answers which of them were touched.
 */
import { compileGlossary, compose, tokenize } from './line';

const WIDGET_ID = 'atfpp-bw-widget';
const CELLS_ID = 'atfpp-bw-cells';
const STYLE_ID = 'atfpp-bw-style';
const GOOGLE_HOSTS_ID = 'atfpp-bw-google-hosts';

// Most cells (pieces of text) that one batch holds, and the most characters.
const MAX_CELLS = 100;
const MAX_CHARS = 12000;

// The widget has this long for a batch, at least; more for a long batch.
const BATCH_LIMIT_MS = 60 * 1000;
const PER_CELL_MS = 500;
// No cell has been touched for this long (after the first one): the widget is finished with this batch.
const IDLE_MS = 4 * 1000;
// The wait for the first cell that the widget touches.
const FIRST_MS = 20 * 1000;

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Wait until a check gives a value.
 *
 * @param {Function} check     Returns a value that is not false, or a falsy value to wait on.
 * @param {number}   timeoutMs The longest wait.
 * @param {number}   stepMs    The time between two checks.
 * @return {Promise<*>} The value, or null after the timeout.
 */
export const waitFor = async (check, timeoutMs, stepMs = 200) => {
    const end = Date.now() + timeoutMs;

    while (Date.now() < end) {
        const value = check();

        if (value) {
            return value;
        }

        await sleep(stepMs);
    }

    return check() || null;
};

/**
 * The hidden container of the widgets (made once). It is not `display: none`: a widget must see its text. It is out of sight, has no
 * opacity and takes no clicks.
 *
 * @return {{widget: HTMLElement, cells: HTMLElement}}
 */
export const ensureContainer = () => {
    if (!document.getElementById(STYLE_ID)) {
        const style = document.createElement('style');

        style.id = STYLE_ID;
        // The widgets translate what is in view, so the container is as large as the window (the cells are scrolled into view by `reveal()`).
        style.textContent = `#${WIDGET_ID}{position:fixed;top:0;left:0;width:100vw;height:100vh;overflow:auto;opacity:0;z-index:-999;pointer-events:none;white-space:pre-wrap;}`
            + `#${WIDGET_ID} .atfpp-bw-host,#${GOOGLE_HOSTS_ID}{display:none;}`
            + 'body>div.skiptranslate iframe.skiptranslate[frameborder][src][style="visibility:visible"]{display:none !important;}'
            + 'body.atfpp-bw-google{top:0px !important;}';
        document.head.appendChild(style);
    }

    let widget = document.getElementById(WIDGET_ID);

    if (!widget) {
        widget = document.createElement('div');
        widget.id = WIDGET_ID;
        widget.setAttribute('aria-hidden', 'true');
        // The page is `notranslate` for Google; this container says that it is the one place that may be translated.
        widget.setAttribute('translate', 'yes');

        const cells = document.createElement('div');

        cells.id = CELLS_ID;
        widget.appendChild(cells);
        document.body.appendChild(widget);
    }

    return { widget, cells: document.getElementById(CELLS_ID) };
};

/**
 * Persistent hidden container for Google Translate host elements so `.goog-te-combo` survives widget cleanup across runs.
 *
 * @return {HTMLElement}
 */
export const ensureGoogleHosts = () => {
    ensureContainer();

    let container = document.getElementById(GOOGLE_HOSTS_ID);

    if (!container) {
        container = document.createElement('div');
        container.id = GOOGLE_HOSTS_ID;
        container.className = 'notranslate';
        container.setAttribute('aria-hidden', 'true');
        container.setAttribute('translate', 'no');
        document.body.appendChild(container);
    }

    return container;
};

/**
 * Remove the hidden container (the run is over).
 *
 * @return {void}
 */
export const removeContainer = () => {
    const widget = document.getElementById(WIDGET_ID);

    if (widget) {
        widget.remove();
    }
};

/**
 * Make the cells of a batch: one cell for each job (a piece of text). The glossary terms of a job are put in `notranslate` spans.
 *
 * @param {HTMLElement} box  The container of the cells.
 * @param {Array}       jobs The jobs of `tokenize()`.
 * @param {string}      lang The language of the text (`lang` attribute).
 * @return {HTMLElement[]} The cells, in the order of the jobs.
 */
export const renderCells = (box, jobs, lang) => {
    box.replaceChildren();

    return jobs.map((job) => {
        const cell = document.createElement('div');

        cell.className = 'atfpp-bw-cell';
        cell.setAttribute('lang', lang);
        cell.dataset.job = String(job.id);

        let at = 0;

        job.terms.forEach((hit, index) => {
            cell.appendChild(document.createTextNode(job.text.slice(at, hit.start)));

            const span = document.createElement('span');

            span.className = 'notranslate';
            span.setAttribute('translate', 'no');
            span.dataset.glossaryIndex = String(index);
            span.textContent = job.text.slice(hit.start, hit.end);
            cell.appendChild(span);
            at = hit.end;
        });

        cell.appendChild(document.createTextNode(job.text.slice(at)));
        box.appendChild(cell);

        return cell;
    });
};

/**
 * The translated text of a cell: the glossary spans are replaced by their glossary translation, the wrappers that a widget added
 * (`font`) go away with the markup.
 *
 * @param {HTMLElement} cell The cell.
 * @param {Object}      job  The job of the cell.
 * @return {string}
 */
export const readCell = (cell, job) => {
    const copy = cell.cloneNode(true);

    copy.querySelectorAll('span[data-glossary-index]').forEach((span) => {
        const hit = job.terms[Number(span.dataset.glossaryIndex)];
        let text = hit ? hit.translation : span.textContent;

        if (hit) {
            // Google drops the space between a text and an inline element, so it is put back where the source had one.
            const before = job.text.charAt(hit.start - 1);
            const after = job.text.charAt(hit.end);
            const previous = span.previousSibling ? span.previousSibling.textContent : '';
            const next = span.nextSibling ? span.nextSibling.textContent : '';

            if (/\s/.test(before) && '' !== previous && !/\s$/.test(previous)) {
                text = ` ${text}`;
            }

            if (/\s/.test(after) && '' !== next && !/^\s/.test(next)) {
                text = `${text} `;
            }
        }

        span.replaceWith(document.createTextNode(text));
    });

    return copy.textContent.trim();
};

/**
 * Scroll the container so that the first cell that the widget has not touched yet is in view (a widget translates what it can see).
 *
 * @param {HTMLElement[]} cells     The cells of the batch.
 * @param {Function}      isTouched Returns true for a cell the widget has done.
 * @return {void}
 */
export const reveal = (cells, isTouched) => {
    const box = document.getElementById(WIDGET_ID);
    const next = cells.find((cell, index) => !isTouched(cell, index));

    if (box && next) {
        box.scrollTop = Math.max(0, next.offsetTop - 10);
    }
};

/**
 * Wait until the widget has touched every cell, or has been idle for a while, or the time is over.
 *
 * @param {Object}   options           Options.
 * @param {number}   options.count     Number of cells.
 * @param {Function} options.touched   Returns the number of cells that the widget touched so far.
 * @param {Function} options.finished  Returns true when the widget says it is finished (optional).
 * @param {Function} options.isStopped Returns true when the worker was stopped.
 * @return {Promise<void>}
 */
export const waitForCells = async ({ count, touched, finished = () => false, isStopped }) => {
    const limit = Math.max(BATCH_LIMIT_MS, count * PER_CELL_MS);
    let start = Date.now();
    let best = 0;
    let lastChange = start;
    let tick = start;

    while (Date.now() - start < limit) {
        if (isStopped()) {
            return;
        }

        // A browser stops a widget in a hidden tab (it makes no progress at all), so the time of a hidden tab does not count: the job
        // waits for the tab to come back instead of ending with lines that were never translated.
        const stamp = Date.now();

        if (document.hidden) {
            start += stamp - tick;
            lastChange += stamp - tick;
            tick = stamp;
            await sleep(250);
            continue;
        }

        tick = stamp;

        const now = touched();

        if (now >= count || finished()) {
            return;
        }

        if (now > best) {
            best = now;
            lastChange = Date.now();
        }

        // The first answer of a widget can take a while (the widget starts up); after that a pause means it is finished.
        if (Date.now() - lastChange > (best > 0 ? IDLE_MS : FIRST_MS)) {
            return;
        }

        await sleep(250);
    }
};

/**
 * Translate lines with a widget.
 *
 * @param {Object}   options           Options.
 * @param {Object}   options.adapter   The adapter of the widget.
 * @param {Array}    options.lines     The lines to translate (`ref`, `text`).
 * @param {Array}    options.glossary  The glossary of the job (as the server gave it).
 * @param {string}   options.from      Source language slug.
 * @param {string}   options.to        Target language slug.
 * @param {Function} options.isStopped Returns true when the worker was stopped.
 * @param {Function} options.onLine    Called with `(ref, text)` for every line ('' when a piece of it was not translated).
 * @return {Promise<string>} `done` or `stopped`.
 */
export const translateWithWidget = async ({ adapter, lines, glossary, from, to, isStopped, onLine }) => {
    const compiled = compileGlossary(glossary);
    const counter = { n: 0 };
    let batch = [];
    let cells = 0;
    let chars = 0;

    const flush = async () => {
        if (0 === batch.length) {
            return;
        }

        // The same piece of text is translated once for the batch.
        const unique = [];
        const byKey = new Map();

        batch.forEach((entry) => entry.jobs.forEach((job) => {
            const key = `${job.text}\u0000${job.terms.map((hit) => `${hit.start}:${hit.end}:${hit.translation}`).join('|')}`;

            if (!byKey.has(key)) {
                byKey.set(key, job);
                unique.push(job);
            }

            job.same = byKey.get(key).id;
        }));

        const answers = unique.length > 0 ? await adapter.run(unique, { from, to, isStopped }) : [];
        const results = {};

        unique.forEach((job, index) => {
            results[job.id] = answers[index];
        });

        const current = batch;

        batch = [];
        cells = 0;
        chars = 0;

        for (const entry of current) {
            const own = {};

            entry.jobs.forEach((job) => {
                own[job.id] = results[job.same];
            });

            await onLine(entry.line.ref, compose(entry.tokens, own));
        }
    };

    for (const line of lines) {
        if (isStopped()) {
            return 'stopped';
        }

        const { tokens, jobs } = tokenize(line.text, compiled, adapter.mode, counter);

        batch.push({ line, tokens, jobs });
        cells += jobs.length;
        chars += String(line.text).length;

        if (cells >= MAX_CELLS || chars >= MAX_CHARS) {
            await flush();
        }
    }

    if (isStopped()) {
        return 'stopped';
    }

    await flush();

    return isStopped() ? 'stopped' : 'done';
};
