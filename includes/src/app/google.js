/**
 * The Google Translate widget as an adapter of `widget.js`.
 *
 * The page widget (`translate.google.com/translate_a/element.js`, loaded by the plugin on the Bulk Translate screen, and by `prepare()`
 * when it is not there, as in the popup of the editor) translates the
 * cells of the hidden container when its language box is set to the target language. The widget marks every cell it translated with
 * a `font` element, which is how a cell that Google left unchanged on purpose ("Parent" in French) is told from a cell that Google never
 * reached.
 */
import { TranslatorError } from './translator';
import { ensureContainer, ensureGoogleHosts, readCell, renderCells, reveal, sleep, waitFor, waitForCells } from './widget';

// Polylang slugs that differ from the language codes of Google Translate.
const GOOGLE_CODES = { he: 'iw', jv: 'jw', nb: 'no' };

/**
 * The code that Google Translate uses for a Polylang language slug.
 *
 * @param {string} slug Polylang language slug.
 * @return {string}
 */
export const googleCode = (slug) => {
    if (GOOGLE_CODES[slug]) {
        return GOOGLE_CODES[slug];
    }

    if ('zh' === slug || (typeof slug === 'string' && slug.startsWith('zh-'))) {
        const locale = (window.atfp_bulk_translate_object?.languageObject || window.atfpApp?.languages)?.[slug]?.locale;

        return locale ? locale.replace('_', '-') : slug;
    }

    return slug;
};

export const isAvailable = () => Boolean(window.google?.translate?.TranslateElement);

const SCRIPT_URL = 'https://translate.google.com/translate_a/element.js';

/**
 * Add the script of the widget to the page when the page does not have it (the Bulk screen loads it with the page; the popup of the
 * editor loads it when Google Translate is used). A blocked script is found by the wait of `prepare()`.
 *
 * @return {void}
 */
const loadScript = () => {
    if (isAvailable() || document.querySelector(`script[src^="${SCRIPT_URL}"]`)) {
        return;
    }

    const script = document.createElement('script');

    script.src = SCRIPT_URL;
    script.async = true;
    document.head.appendChild(script);
};

const hosts = new Map();
// What the adapter changed on the page, so it takes back only that.
const changed = { title: null, notranslate: false };
let titleTimer = null;

const select = (combo, code) => {
    combo.value = code;
    combo.dispatchEvent(new Event('change', { bubbles: true }));
};

const touchedCells = (cells) => cells.filter((cell) => null !== cell.querySelector('font')).length;

export default {
    id: 'google-translate',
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
        loadScript();

        // A blocked script ends the job with a clear message instead of a wait that never ends.
        const loaded = await waitFor(isAvailable, 10000);

        if (!loaded) {
            throw new TranslatorError('Google Translate could not be loaded. Please check that translate.google.com is not blocked.', 'failed');
        }

        if (titleTimer) {
            clearTimeout(titleTimer);
            titleTimer = null;
        }

        const hostBox = ensureGoogleHosts();
        const key = googleCode(from);
        let state = hosts.get(key);

        if (!state || !hostBox.contains(state.host)) {
            const host = document.createElement('div');

            host.className = 'atfpp-bw-host';
            host.id = `atfpp-bw-host-${key}`;
            hostBox.insertBefore(host, hostBox.firstChild);

            // eslint-disable-next-line no-new
            new window.google.translate.TranslateElement({ pageLanguage: key, autoDisplay: false }, host.id);

            state = { host };
            hosts.set(key, state);
        }

        const combo = await waitFor(() => state.host.querySelector('.goog-te-combo'), 10000);

        if (!combo) {
            hosts.delete(key);
            throw new TranslatorError('Google Translate could not start in this browser tab. Please reload the page and try again.', 'failed');
        }

        // The list of languages is filled a moment after the box is made, so the wait is for the language itself.
        const option = await waitFor(() => combo.querySelector(`option[value="${googleCode(to)}"]`), 10000);

        if (!option) {
            throw new TranslatorError(`Google Translate does not support the language ${to}.`, 'unsupported');
        }

        state.combo = combo;

        // The page itself is never translated, only the hidden container (it says `translate="yes"`). The widget changes the title of
        // the page, so the title is kept and put back.
        if (null === changed.title) {
            changed.title = document.title;
        }

        if (!document.body.classList.contains('notranslate')) {
            document.body.classList.add('notranslate');
            changed.notranslate = true;
        }

        document.body.classList.add('atfpp-bw-google');
    },

    /**
     * Translate the cells of a batch.
     *
     * @param {Array}  jobs                  The pieces of text.
     * @param {Object} options               Options.
     * @param {string} options.from          Source language slug.
     * @param {string} options.to            Target language slug.
     * @param {Function} options.isStopped   Returns true when the worker was stopped.
     * @return {Promise<Array<string|null>>} The translation of each job, null when Google did not touch the cell.
     */
    async run(jobs, { from, to, isStopped }) {
        const { cells: box } = ensureContainer();
        const { combo } = hosts.get(googleCode(from));
        const code = googleCode(to);

        // The widget translates every cell that is put into the box with the language that is selected at that moment, and it marks the
        // cell as translated. A batch of a new language put in while the language of the batch before it is still selected would come
        // back in that earlier language (the page of the second language read the text of the first). Taking the language off with an empty
        // choice does not help: the widget keeps translating into the last language. So the target language is selected while the box is
        // empty, and the cells are put in afterwards: the widget translates them into the target language at once. A language that is
        // selected already (the next batch of the same job) is not selected again, Google ignores a repeat.
        box.replaceChildren();

        if (combo.value !== code) {
            select(combo, code);
            await sleep(300);
        }

        if (isStopped()) {
            return jobs.map(() => null);
        }

        const cells = renderCells(box, jobs, googleCode(from));

        await waitForCells({
            count: cells.length,
            touched: () => {
                reveal(cells, (cell) => null !== cell.querySelector('font'));

                return touchedCells(cells);
            },
            isStopped,
        });

        return jobs.map((job, index) => (null !== cells[index].querySelector('font') ? readCell(cells[index], job) : null));
    },

    /**
     * Remove what the adapter added to the page. The widget is asked to put the original text back and has a moment to do it (the
     * caller removes the container after this). When it does not take its mark off the page, the page is not given back to the widget:
     * the shield of `notranslate` stays on the body, so the page is never left translated (the widget goes on translating what is not
     * under that class, and the page had been translated by it before).
     *
     * @return {Promise<void>}
     */
    async release() {
        // Back to the original text for the widget, then what the widget changed on the page is put back.
        hosts.forEach((state) => {
            try {
                if (state.combo) {
                    select(state.combo, '');
                }
            } catch (error) {
                // The widget is being removed anyway.
            }
        });

        // The widget marks the page with `translated-ltr` or `translated-rtl` while its text is translated.
        const restored = 0 === hosts.size || Boolean(await waitFor(() => !/\btranslated-(ltr|rtl)\b/.test(document.documentElement.className), 1500));

        document.body.classList.remove('atfpp-bw-google');

        if (changed.notranslate && restored) {
            document.body.classList.remove('notranslate');
        }

        const title = changed.title;

        // The widget remembers the language in a cookie; a page that loads later must not start translated.
        if (null !== title) {
            ['/', ''].forEach((path) => {
                document.cookie = `googtrans=; expires=Thu, 01 Jan 1970 00:00:00 UTC${path ? `; path=${path}` : ''}`;
                document.cookie = `googtrans=; expires=Thu, 01 Jan 1970 00:00:00 UTC${path ? `; path=${path}` : ''}; domain=${window.location.hostname}`;
            });

            document.title = title;
            // The widget puts the original title back by itself a moment later; this makes sure it is the one of the page.
            titleTimer = setTimeout(() => {
                document.title = title;
                titleTimer = null;
            }, 1500);
        }

        changed.notranslate = false;
        changed.title = null;
    },
};
