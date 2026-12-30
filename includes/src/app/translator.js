/**
 * The built-in Translator of Chrome and Edge.
 *
 * One translator is kept for each language pair for the whole run (the promise is cached), every call has a time limit and is tried
 * again, and a line is translated piece by piece: the placeholders of the server (`<x1>`, `</x1>`, `<x1/>`) are never given to the
 * Translator and are put back exactly where they were.
 */
import { __, sprintf } from '@wordpress/i18n';
import { compose, tokenize } from './line';

// The names of the built-in providers, as the provider cards show them.
export const BUILT_IN_LABELS = {
    'chrome-built-in-ai': 'Chrome Built-in AI',
    'edge-built-in-ai': 'Edge Built-in AI',
};

const TRANSLATE_TIMEOUT_MS = 60 * 1000;
const TRANSLATE_RETRIES = 2;
// The language pack must start to download within this time, and every sign of a download gives it this time again.
const CREATE_IDLE_MS = 90 * 1000;

/**
 * An error of the Translator. `code` is `unsupported` (no Translator or the pair is not offered), `gesture` (the browser needs a
 * click to download the language pack) or `failed`.
 */
export class TranslatorError extends Error {
    constructor(message, code = 'failed') {
        super(message);
        this.name = 'TranslatorError';
        this.code = code;
    }
}

/**
 * The browser: `Chrome`, `Edge` or `Other`.
 *
 * @return {string}
 */
export const browserKind = () => {
    const brands = navigator && navigator.userAgentData && navigator.userAgentData.brands;

    if (brands) {
        let kind = 'Other';

        brands.forEach((data) => {
            if ('Google Chrome' === data.brand) {
                kind = 'Chrome';
            } else if ('Microsoft Edge' === data.brand) {
                kind = 'Edge';
            }
        });

        return kind;
    }

    if ((navigator.userAgent || '').includes('Edg')) {
        return 'Edge';
    }

    return Object.prototype.hasOwnProperty.call(window, 'chrome') ? 'Chrome' : 'Other';
};

/**
 * The Translator API of this browser, in the shape `{ create, availability }`, or null.
 *
 * @return {Object|null}
 */
const api = () => {
    if (self.Translator && 'function' === typeof self.Translator.create) {
        return {
            create: (options) => self.Translator.create(options),
            availability: (options) => ('function' === typeof self.Translator.availability ? self.Translator.availability(options) : Promise.resolve('unknown')),
        };
    }

    if (self.ai && self.ai.translator && 'function' === typeof self.ai.translator.create) {
        return {
            create: (options) => self.ai.translator.create(options),
            availability: () => Promise.resolve('unknown'),
        };
    }

    if (self.translation && 'function' === typeof self.translation.createTranslator) {
        return {
            create: (options) => self.translation.createTranslator(options),
            availability: () => Promise.resolve('unknown'),
        };
    }

    return null;
};

export const hasTranslator = () => null !== api();

const withTimeout = (promise, ms) => new Promise((resolve, reject) => {
    const timer = setTimeout(() => {
        const error = new TranslatorError('The browser took too long to translate.', 'failed');
        error.timeout = true;
        reject(error);
    }, ms);

    promise.then(
        (value) => {
            clearTimeout(timer);
            resolve(value);
        },
        (error) => {
            clearTimeout(timer);
            reject(error);
        }
    );
});

// Whether the page has a click that the browser still counts (the API is missing in old browsers: then the call is just tried).
const hasClick = () => !(self.navigator && self.navigator.userActivation) || true === self.navigator.userActivation.isActive;

const isGestureError = (error) => Boolean(error) && ('NotAllowedError' === error.name || /user (gesture|activation)/i.test(String(error.message || '')));

// The names of the Polylang slug and its base (pt-br gives pt), in the order they are tried.
const candidates = (slug) => {
    const lower = String(slug || '').toLowerCase();
    const base = lower.split('-')[0];

    return base && base !== lower ? [lower, base] : [lower];
};

/**
 * The first pair of language names (the Polylang slug, then its base) that the translator can do, or null.
 *
 * @param {Object} translator The API of `api()`.
 * @param {string} from       Source language slug.
 * @param {string} to         Target language slug.
 * @return {Promise<Object|null>} `{ sourceLanguage, targetLanguage }`.
 */
const choosePair = async (translator, from, to) => {
    for (const source of candidates(from)) {
        for (const target of candidates(to)) {
            let status = 'unknown';

            try {
                status = await translator.availability({ sourceLanguage: source, targetLanguage: target });
            } catch (error) {
                status = 'unknown';
            }

            if (!['unavailable', 'no'].includes(status)) {
                return { sourceLanguage: source, targetLanguage: target, status };
            }
        }
    }

    return null;
};

/**
 * Whether this browser has a translator and it can do a language pair. Nothing is downloaded or created.
 *
 * @param {string} from Source language slug.
 * @param {string} to   Target language slug.
 * @return {Promise<boolean>}
 */
export const pairAvailable = async (from, to) => {
    const translator = api();

    return null !== translator && null !== (await choosePair(translator, from, to));
};

const translators = new Map();

/**
 * The translator of a language pair (created once; a failed creation is forgotten, so the next call tries again).
 *
 * @param {string}   from       Source language (a Polylang slug).
 * @param {string}   to         Target language.
 * @param {Function} onProgress Called with the share (0 to 1) of the language pack that is downloaded.
 * @return {Promise<Object>} The translator.
 * @throws {TranslatorError}
 */
const pairMessage = (pair, provider) => sprintf(
    /* translators: 1: translation provider, 2: source language, 3: target language. */
    __('%1$s can not translate from %2$s to %3$s.', 'automatic-translations-for-polylang'),
    BUILT_IN_LABELS[provider],
    pair[0],
    pair[1]
);

const translatorFor = (from, to, onProgress = () => {}) => {
    const key = `${from}|${to}`;

    if (translators.has(key)) {
        return translators.get(key);
    }

    const created = (async () => {
        const translator = api();

        if (!translator) {
            throw new TranslatorError('The built-in translator is not available in this browser.', 'unsupported');
        }

        const { status, ...chosen } = (await choosePair(translator, from, to)) || {};

        if (!chosen.sourceLanguage) {
            const error = new TranslatorError('', 'unsupported');
            error.unsupportedPair = [from, to];
            error.message = pairMessage(error.unsupportedPair, 'Edge' === browserKind() ? 'edge-built-in-ai' : 'chrome-built-in-ai');
            throw error;
        }

        // A language pack that is still to be downloaded can only be created inside a click. Without one nothing is called, so the browser logs no error.
        if (['downloadable', 'downloading', 'after-download'].includes(status) && !hasClick()) {
            throw new TranslatorError('The browser needs a click to download the language pack.', 'gesture');
        }

        try {
            // A browser that never starts the download leaves create() waiting for ever: the wait ends when nothing happens for a while.
            let idle = null;
            let giveUp = () => {};
            const stuck = new Promise((resolve, reject) => {
                giveUp = () => {
                    clearTimeout(idle);
                    idle = setTimeout(() => reject(new TranslatorError('The browser did not start the language pack download. Check the browser settings for the built-in translator and try again.', 'failed')), CREATE_IDLE_MS);
                };
            });

            giveUp();

            try {
                return await Promise.race([
                    translator.create({
                        ...chosen,
                        monitor: (monitor) => {
                            monitor.addEventListener('downloadprogress', (event) => {
                                giveUp();
                                onProgress(Number(event.loaded) || 0);
                            });
                        },
                    }),
                    stuck,
                ]);
            } finally {
                clearTimeout(idle);
            }
        } catch (error) {
            if (error instanceof TranslatorError) {
                throw error;
            }

            if (isGestureError(error)) {
                throw new TranslatorError('The browser needs a click to download the language pack.', 'gesture');
            }

            throw new TranslatorError(String((error && error.message) || 'The translator could not be created.'), 'failed');
        }
    })();

    translators.set(key, created);
    created.catch(() => translators.delete(key));

    return created;
};

/**
 * Get the translator of a language pair, naming the provider of the caller when the pair is not supported.
 *
 * @param {string}   from       Source language.
 * @param {string}   to         Target language.
 * @param {Function} onProgress Called with the share of the language pack that is downloaded.
 * @param {string}   provider   Provider id (optional).
 * @return {Promise<Object>} The translator.
 */
export const getTranslator = (from, to, onProgress = () => {}, provider = '') => {
    const promise = translatorFor(from, to, onProgress);

    if (!BUILT_IN_LABELS[provider]) {
        return promise;
    }

    return promise.catch((error) => {
        if (error && error.unsupportedPair) {
            throw new TranslatorError(pairMessage(error.unsupportedPair, provider), error.code);
        }

        throw error;
    });
};

/**
 * Forget the translators (the run is over).
 *
 * @return {void}
 */
export const releaseTranslators = () => {
    translators.forEach((promise) => {
        promise.then((translator) => translator && 'function' === typeof translator.destroy && translator.destroy()).catch(() => {});
    });
    translators.clear();
};

/**
 * Translate a piece of text (no placeholders in it), with a time limit and new tries.
 *
 * @param {Object} translator The translator.
 * @param {string} text       The text.
 * @return {Promise<string>}
 */
const translateText = async (translator, text) => {
    let last = null;

    for (let attempt = 0; attempt <= TRANSLATE_RETRIES; attempt++) {
        try {
            const result = await withTimeout(translator.translate(text), TRANSLATE_TIMEOUT_MS);

            return 'string' === typeof result ? result : '';
        } catch (error) {
            last = error;
            if (error && error.timeout) {
                break;
            }
        }
    }

    throw last instanceof TranslatorError ? last : new TranslatorError(String((last && last.message) || 'The translation failed.'), 'failed');
};

/**
 * Translate one line of the server: the text pieces are translated, the placeholders stay where they are.
 *
 * @param {Object} translator The translator.
 * @param {string} line       The `text` of a segment (HTML entities as the server wrote them, placeholders as `<x1>`).
 * @param {Array}  glossary   The compiled glossary of the job (`compileGlossary()`); a term is not translated, it is replaced by its
 *                            glossary translation, and the text around it is translated in pieces.
 * @return {Promise<string>} The translated line with the same placeholders.
 */
export const translateLine = async (translator, line, glossary = []) => {
    const { tokens, jobs } = tokenize(line, glossary, 'split', { n: 0 });
    const results = {};

    for (const job of jobs) {
        // An empty answer for a piece that has letters means the line was not translated: the whole line is given back empty, so the
        // worker sends nothing for it and the server counts it as missing.
        results[job.id] = (await translateText(translator, job.text)).trim();

        if ('' === results[job.id]) {
            return '';
        }
    }

    return compose(tokens, results);
};
