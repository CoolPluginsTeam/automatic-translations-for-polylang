/**
 * The Yandex Translate page widget (`tr_page.js`) as an adapter of `widget.js`.
 *
 * The widget is limited to the hidden container (its `element` option) so the page of the admin is never touched. It tells when it has
 * finished (`complete`) and when a part failed (`portionError`, `error`). It has no marker on a cell, so after `complete` without an
 * error a cell that is unchanged is a text that Yandex returned as it was (a name, a brand), which counts as translated like a
 * "touched" cell of Google; after an error, or when `complete` did not come in time, an unchanged cell counts as missing.
 */
import yandexLanguages from './yandex-languages';
import { TranslatorError } from './translator';
import { ensureContainer, readCell, renderCells, reveal, sleep, waitFor, waitForCells } from './widget';

const SCRIPT_URL = 'https://yastatic.net/s3/translate/v21.4.7/js/tr_page.js';
const API_URL = 'https://translate.yandex.net/api/v1/tr.json/translate';

/**
 * The code that Yandex Translate uses for a Polylang language slug, or '' when Yandex does not offer the language. A regional slug
 * (`pt-br`) falls back to its base language (`pt`), except Chinese: the base `zh` is the simplified script, which is not what a
 * traditional Chinese slug (`zh-hant`) asks for.
 *
 * @param {string} slug Polylang language slug.
 * @return {string}
 */
export const yandexCode = (slug) => {
    const list = yandexLanguages();
    const code = String(slug || '').toLowerCase().replace('_', '-');
    const base = code.split('-')[0];

    if (list.includes(code)) {
        return code;
    }

    return base !== code && 'zh' !== base && list.includes(base) ? base : '';
};

/**
 * Whether Yandex Translate offers a language.
 *
 * @param {string} slug Polylang language slug.
 * @return {boolean}
 */
export const supportsLanguage = (slug) => '' !== yandexCode(slug);

let loading = null;
let translator = null;
// What the current batch needs to know from the events of the widget.
const current = { finished: false, failed: false };

const loadScript = () => {
    if (window.yt && window.yt.PageTranslator) {
        return Promise.resolve();
    }

    if (!loading) {
        loading = new Promise((resolve, reject) => {
            const script = document.createElement('script');

            script.src = SCRIPT_URL;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error('blocked'));
            document.head.appendChild(script);
        });
        loading.catch(() => {
            loading = null;
        });
    }

    return loading;
};

export default {
    id: 'yandex-translate',
    mode: 'span',

    /**
     * Get the widget ready for a language pair.
     *
     * @param {string} from Source language slug.
     * @param {string} to   Target language slug.
     * @return {Promise<void>}
     * @throws {TranslatorError}
     */
    async prepare(from, to) {
        if (!supportsLanguage(to) || !supportsLanguage(from)) {
            throw new TranslatorError(`Yandex Translate does not support the language ${supportsLanguage(from) ? to : from}.`, 'unsupported');
        }

        try {
            await loadScript();
        } catch (error) {
            throw new TranslatorError('Yandex Translate could not be loaded. Please check that yastatic.net is not blocked.', 'failed');
        }

        const ready = await waitFor(() => window.yt && window.yt.PageTranslator, 10000);

        if (!ready) {
            throw new TranslatorError('Yandex Translate could not be loaded. Please check that yastatic.net is not blocked.', 'failed');
        }

        const { cells: box } = ensureContainer();

        if (!translator || translator.atfppBox !== box) {
            translator = new window.yt.PageTranslator({
                element: box,
                srv: 'tr-url-widget',
                url: API_URL,
                autoSync: false,
                maxPortionLength: 600,
            });
            translator.atfppBox = box;
            translator.on('complete', () => {
                current.finished = true;
            });
            translator.on('error', () => {
                current.failed = true;
            });
            translator.on('portionError', () => {
                current.failed = true;
            });
        }
    },

    /**
     * Translate the cells of a batch.
     *
     * @param {Array}  jobs                  The pieces of text.
     * @param {Object} options               Options.
     * @param {string} options.from          Source language slug.
     * @param {string} options.to            Target language slug.
     * @param {Function} options.isStopped   Returns true when the worker was stopped.
     * @return {Promise<Array<string|null>>} The translation of each job, null when the cell was not translated.
     */
    async run(jobs, { from, to, isStopped }) {
        const { cells: box } = ensureContainer();
        const cells = renderCells(box, jobs, from);

        current.finished = false;
        current.failed = false;

        await sleep(100);

        if (isStopped()) {
            return jobs.map(() => null);
        }

        translator.translate(yandexCode(from), yandexCode(to));

        const isChanged = (cell, index) => cell.textContent !== jobs[index].text;

        await waitForCells({
            count: cells.length,
            touched: () => {
                reveal(cells, isChanged);

                return cells.filter(isChanged).length;
            },
            finished: () => current.finished,
            isStopped,
        });

        // Yandex sets the text of a cell and nothing else, so the last answer of the widget may come a moment after `complete`.
        await sleep(200);

        const trusted = current.finished && !current.failed;

        return jobs.map((job, index) => {
            const cell = cells[index];

            // A text that came back as it was is a translation only when the widget finished without an error.
            if (!trusted && cell.textContent === job.text) {
                return null;
            }

            return readCell(cell, job);
        });
    },

    /**
     * Forget the widget (the run is over).
     *
     * @return {void}
     */
    release() {
        if (translator && 'function' === typeof translator.abort) {
            try {
                translator.abort();
            } catch (error) {
                // The widget is being dropped anyway.
            }
        }

        translator = null;
    },
};
