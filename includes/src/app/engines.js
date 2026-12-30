/**
 * The engines of the worker: what translates the lines of a job, by the provider id of the queue.
 *
 * Every engine has `prepare()` (get ready for the language pair of the job; it throws a `TranslatorError` when this browser can not
 * translate the pair), `translate(lines, { isStopped, onLine })` (answers `done` or `stopped`; `onLine(ref, text)` is called for every
 * line, with '' when a piece of the line was not translated) and, for a widget, `release()`.
 */
import { compileGlossary } from './line';
import { getTranslator, hasTranslator, translateLine } from './translator';
import { removeContainer, translateWithWidget } from './widget';
import google, { isAvailable as isGoogleAvailable } from './google';
import yandex, { supportsLanguage as supportsYandexLanguage } from './yandex';

const WIDGETS = { 'google-translate': google, 'yandex-translate': yandex };

/**
 * Make the engine of a claimed job.
 *
 * @param {Object} job The answer of `claim`.
 * @return {{prepare: Function, translate: Function}}
 */
export const createEngine = (job) => {
    const adapter = WIDGETS[job.provider];

    if (adapter) {
        return {
            prepare: () => adapter.prepare(job.from_lang, job.to_lang),
            translate: (lines, { isStopped, onLine }) => translateWithWidget({
                adapter,
                lines,
                glossary: job.glossary,
                from: job.from_lang,
                to: job.to_lang,
                isStopped,
                onLine,
            }),
        };
    }

    // Chrome AI and Edge AI: the built-in Translator, one line after the other.
    const glossary = compileGlossary(job.glossary);
    let translator = null;

    return {
        prepare: async () => {
            translator = await getTranslator(job.from_lang, job.to_lang, undefined, job.provider);
        },
        translate: async (lines, { isStopped, onLine }) => {
            // The same lines are not translated twice in a job.
            const cache = new Map();

            for (const line of lines) {
                if (isStopped()) {
                    return 'stopped';
                }

                let text = cache.get(line.text);

                if (undefined === text) {
                    text = await translateLine(translator, line.text, glossary);
                    cache.set(line.text, text);
                }

                await onLine(line.ref, text);
            }

            return 'done';
        },
    };
};

/**
 * Remove what the widgets added to the page (the run is over). A widget takes its marks off the page first, then the container goes.
 *
 * @return {Promise<void>}
 */
export const releaseWidgets = async () => {
    await Promise.all(Object.values(WIDGETS).map((adapter) => adapter.release()));
    removeContainer();
};

/**
 * Whether a provider of the queue can be run in this tab.
 *
 * @param {string} provider Provider id of the queue.
 * @return {boolean}
 */
export const canRun = (provider) => {
    if ('google-translate' === provider) {
        return isGoogleAvailable();
    }

    // The Yandex script is loaded on demand from the worker, so it is always possible to try.
    if ('yandex-translate' === provider) {
        return true;
    }

    // Chrome AI and Edge AI: any browser that has the Translator API.
    return ['chrome-built-in-ai', 'edge-built-in-ai'].includes(provider) && hasTranslator();
};

/**
 * The providers of the queue that this tab can translate with (a claim takes only these).
 *
 * @return {string[]}
 */
export const providersForThisTab = () => ['chrome-built-in-ai', 'edge-built-in-ai', 'google-translate', 'yandex-translate'].filter(canRun);

/**
 * Whether a provider offers a language (only Yandex has a list that can be read before the widget runs).
 *
 * @param {string} provider Provider id of the queue.
 * @param {string} slug     Polylang language slug.
 * @return {boolean}
 */
export const supportsLanguage = (provider, slug) => ('yandex-translate' === provider ? supportsYandexLanguage(slug) : true);
