/**
 * One line of the server, taken apart for a translator that only knows plain text, and put together again.
 *
 * A line is the `text` of a segment: text with the placeholders of the server (`<x1>`, `</x1>`, `<x1/>`) and HTML entities as the server
 * wrote them. The placeholders are never given to a translator. The text pieces between them are (a piece that is only an anchor, a URL,
 * an e-mail address, a @handle, or has no letter, is kept as it is). Glossary terms inside a piece are not translated by the engine: the
 * term is put back as the glossary translation.
 *
 * Two ways to treat a glossary term:
 * - `split`: the text around the term is translated in pieces and the glossary translation is put between them (the Translator API of
 *   Chrome and Edge has no way to skip a word).
 * - `span`: the whole piece goes to the engine with the term in a `notranslate` span, and the span is replaced afterwards (the Google
 *   widget keeps such a span, so the sentence keeps its word order).
 */

// A piece that is only an anchor, a URL, an e-mail address or a @handle is never translated.
const KEEP = [/^#[\w\-.:]+$/u, /^(?:https?:|mailto:|tel:|ftp:)\/{0,2}\S+$/iu, /^www\.\S+$/iu, /^\/(?:[\w\-.%~]+\/)+[\w\-.%~]*(?:[?#]\S*)?$/u, /^[^\s@]+@[^\s@]+\.[^\s@]+$/u, /^@[\w.]+$/u];

const PLACEHOLDER = /(<\/?x\d+\s*\/?>)/g;

const WORD = '[\\p{L}\\p{N}_]';

export const decode = (html) => {
    const box = document.createElement('textarea');

    box.innerHTML = html;

    return box.value;
};

export const encode = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\u00a0/g, '&nbsp;');

const escapeRegExp = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/**
 * Whether a piece of plain text is worth translating (it has a letter and is not an anchor, URL, e-mail or handle).
 *
 * @param {string} core The text, trimmed.
 * @return {boolean}
 */
export const isTranslatable = (core) => '' !== core && /\p{L}/u.test(core) && !KEEP.some((pattern) => pattern.test(core));

/**
 * Get the glossary ready: the longest term first, each with its regular expression (whole word, any case).
 *
 * @param {Array<{term: string, translation: string}>} terms The glossary of a job.
 * @return {Array<{term: string, translation: string, re: RegExp}>}
 */
export const compileGlossary = (terms) => (Array.isArray(terms) ? terms : [])
    .filter((item) => item && 'string' === typeof item.term && '' !== item.term.trim() && 'string' === typeof item.translation)
    .map((item) => ({
        term: item.term,
        translation: item.translation,
        re: new RegExp(`(?<!${WORD})${escapeRegExp(item.term)}(?!${WORD})`, 'giu'),
    }))
    .sort((a, b) => b.term.length - a.term.length);

/**
 * The places of the glossary terms in a text, left to right, no two overlapping (the longest term wins).
 *
 * @param {string} text     Plain text.
 * @param {Array}  glossary The compiled glossary.
 * @return {Array<{start: number, end: number, translation: string}>}
 */
export const findTerms = (text, glossary) => {
    const found = [];

    glossary.forEach((entry) => {
        entry.re.lastIndex = 0;

        let match = entry.re.exec(text);

        while (match) {
            const start = match.index;
            const end = start + match[0].length;

            if (!found.some((other) => start < other.end && end > other.start)) {
                found.push({ start, end, translation: entry.translation });
            }

            match = entry.re.exec(text);
        }
    });

    return found.sort((a, b) => a.start - b.start);
};

/**
 * Take a line apart.
 *
 * `tokens` are put together again by `compose()`; `jobs` are the pieces of text an engine has to translate. A job has an `id`, the
 * plain `text` and, in `span` mode, the `terms` (the glossary hits inside the text: `start`, `end`, `translation`).
 *
 * @param {string} line     The `text` of a segment.
 * @param {Array}  glossary The compiled glossary.
 * @param {string} mode     `split` or `span`.
 * @param {Object} counter  `{ n }`: the next job id (shared by the lines of a batch).
 * @return {{tokens: Array, jobs: Array}}
 */
export const tokenize = (line, glossary, mode, counter) => {
    const tokens = [];
    const jobs = [];

    String(line).split(PLACEHOLDER).forEach((part, i) => {
        // Odd parts are the placeholders.
        if (1 === i % 2 || '' === part) {
            tokens.push({ raw: part });
            return;
        }

        const plain = decode(part);
        const core = plain.trim();

        if (!isTranslatable(core)) {
            tokens.push({ raw: part });
            return;
        }

        const lead = plain.slice(0, plain.indexOf(core));
        const tail = plain.slice(lead.length + core.length);
        const hits = findTerms(core, glossary);

        if (0 === hits.length) {
            const job = { id: counter.n++, text: core, terms: [] };

            jobs.push(job);
            tokens.push({ lead, tail, job: job.id });
            return;
        }

        // The text between the hits (and before and after them).
        const between = [];
        let at = 0;

        hits.forEach((hit) => {
            between.push(core.slice(at, hit.start));
            at = hit.end;
        });

        between.push(core.slice(at));

        const hasText = between.some((piece) => /\p{L}/u.test(piece));

        if ('span' === mode && hasText) {
            const job = { id: counter.n++, text: core, terms: hits };

            jobs.push(job);
            tokens.push({ lead, tail, job: job.id });
            return;
        }

        // `split`, or a piece that is only glossary terms: the parts are built one by one.
        const items = [];

        between.forEach((piece, index) => {
            if ('' !== piece) {
                const inner = piece.trim();

                if (isTranslatable(inner)) {
                    const job = { id: counter.n++, text: inner, terms: [] };

                    jobs.push(job);
                    items.push({ lead: piece.slice(0, piece.indexOf(inner)), tail: piece.slice(piece.indexOf(inner) + inner.length), job: job.id });
                } else {
                    items.push({ plain: piece });
                }
            }

            if (index < hits.length) {
                items.push({ plain: hits[index].translation });
            }
        });

        tokens.push({ lead, tail, items });
    });

    return { tokens, jobs };
};

/**
 * Put a line together again.
 *
 * @param {Array}  tokens  The tokens of `tokenize()`.
 * @param {Object} results Job id to the translated plain text (a missing or empty result means the line is not translated).
 * @return {string} The line, or '' when a piece was not translated (the server counts the line as missing).
 */
export const compose = (tokens, results) => {
    let out = '';

    for (const token of tokens) {
        if (undefined !== token.raw) {
            out += token.raw;
            continue;
        }

        if (undefined !== token.job) {
            const text = results[token.job];

            if ('string' !== typeof text || '' === text.trim()) {
                return '';
            }

            out += encode(token.lead) + encode(text.trim()) + encode(token.tail);
            continue;
        }

        let inner = '';

        for (const item of token.items) {
            if (undefined !== item.plain) {
                inner += encode(item.plain);
                continue;
            }

            const text = results[item.job];

            if ('string' !== typeof text || '' === text.trim()) {
                return '';
            }

            inner += encode(item.lead) + encode(text.trim()) + encode(item.tail);
        }

        out += encode(token.lead) + inner + encode(token.tail);
    }

    return out;
};
