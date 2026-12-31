/**
 * The run of one popup: it starts the session, translates the lines in this tab with the provider of the browser, sends them to the
 * server for the check of the tags and keeps the rows. It knows nothing of React: it tells the screen what changed through `onChange`.
 */
import { __ } from '@wordpress/i18n';
import { createEngine, releaseWidgets } from '../engines';
import { browserKind, getTranslator, releaseTranslators } from '../translator';
import { post } from './api';

const LAST_PASS = 2;

// What the tab has translated goes to the server when this many lines are waiting, or this long after the last send.
const SEND_LINES = 20;
const SEND_MS = 3000;

/**
 * Make a run.
 *
 * @param {Object}   config   The popup config.
 * @param {Function} onChange Called with the state each time it changes: `phase` (`idle`, `starting`, `running`, `done` or `failed`),
 *                            `rows`, `message` (why it failed) and `counts`.
 * @return {Object} `start( provider )`, `result( edits )` and `close()`.
 */
export const createRun = (config, onChange) => {
    const controller = new AbortController();
    const state = { phase: 'idle', rows: [], message: '', counts: { done: 0, open: 0, errors: 0 } };
    let token = '';

    const recount = () => {
        let done = 0;
        let open = 0;

        state.rows.forEach((row) => {
            if ('' === row.text.trim()) {
                return;
            }

            if ('filled' === row.state) {
                ++done;
            } else if ('error' !== row.state) {
                ++open;
            }
        });

        state.counts = { done, open, errors: state.rows.filter((row) => 'error' === row.state).length };
    };

    const emit = () => {
        recount();
        onChange({ ...state, rows: state.rows.slice() });
    };

    const fail = (message) => {
        state.phase = 'failed';
        state.message = message;
        emit();
    };

    const rowOf = (ref) => state.rows.find((row) => row.ref === ref);

    const setRows = (refs, patch) => {
        refs.forEach((ref) => {
            const row = rowOf(ref);

            if (row) {
                Object.assign(row, patch);
            }
        });
    };

    const textOf = (response, fallback) => (response.data && response.data.message ? response.data.message : fallback);

    /**
     * The loop of a browser provider: the engine of the browser worker translates the lines one batch after the other, the lines go to
     * the server for the check of the tags, and what the server did not keep (or the engine did not reach) is translated again (pass 1
     * and 2) before the row shows the error. A line is shown in its row as soon as the engine has it; the check of the server follows.
     *
     * @param {string} provider The provider id.
     * @return {Promise<void>}
     */
    const browserLoop = async (provider) => {
        const isStopped = () => controller.signal.aborted;
        // In Edge the card with the Chrome id is shown as Edge Built-in AI; the engine names the provider of that card.
        const engineProvider = 'chrome-built-in-ai' === provider && 'Edge' === browserKind() ? 'edge-built-in-ai' : provider;
        const engine = createEngine({ provider: engineProvider, from_lang: config.sourceLang, to_lang: config.targetLang, glossary: [] });
        const invalid = new Set();
        let unsent = {};
        let lastSend = Date.now();
        let refs = state.rows.filter((row) => 'waiting' === row.state).map((row) => row.ref);

        try {
            await engine.prepare();
        } catch (error) {
            fail((error && error.message) || __('This browser can not translate these languages.', 'automatic-translations-for-polylang'));
            releaseTranslators();
            await releaseWidgets();

            return;
        }

        // The lines that the tab has go to the server. The server keeps the good ones; a line that it did not keep is asked again.
        const send = async () => {
            const batch = unsent;

            unsent = {};
            lastSend = Date.now();

            if (0 === Object.keys(batch).length) {
                return;
            }

            let response;

            try {
                response = await post(config, 'translated', { token, translations: batch }, controller.signal);
            } catch (error) {
                if (!isStopped()) {
                    setRows(Object.keys(batch), { state: 'error', translation: '', error: __('The connection to the server failed.', 'automatic-translations-for-polylang') });
                }

                return;
            }

            if (200 === response.status) {
                Object.keys(response.data.translations || {}).forEach((ref) => setRows([ref], { translation: response.data.translations[ref], state: 'filled', error: '' }));

                (response.data.invalid || []).forEach((ref) => {
                    invalid.add(ref);
                    setRows([ref], { translation: '', state: 'waiting' });
                });
            } else if ([409, 410].includes(response.status)) {
                fail(textOf(response, __('The translation could not go on. Please start it again.', 'automatic-translations-for-polylang')));
            } else {
                setRows(Object.keys(batch), { state: 'error', translation: '', error: textOf(response, __('The server did not accept the translation.', 'automatic-translations-for-polylang')) });
            }
        };

        const onLine = async (ref, text) => {
            if ('' !== text) {
                unsent[ref] = text;
                setRows([ref], { translation: text, state: 'filled', error: '' });
                emit();
            }

            if (Object.keys(unsent).length >= SEND_LINES || Date.now() - lastSend > SEND_MS) {
                await send();
            }
        };

        try {
            for (let pass = 0; pass <= LAST_PASS && refs.length > 0 && !isStopped() && 'failed' !== state.phase; pass++) {
                setRows(refs, { state: 'translating' });
                emit();

                // eslint-disable-next-line no-await-in-loop
                await engine.translate(refs.map((ref) => ({ ref, text: rowOf(ref).text })), { isStopped, onLine });
                // eslint-disable-next-line no-await-in-loop
                await send();

                refs = refs.filter((ref) => 'filled' !== rowOf(ref).state && 'error' !== rowOf(ref).state);

                setRows(refs, { state: 'waiting' });
                emit();
            }
        } catch (error) {
            if (!isStopped() && 'failed' !== state.phase) {
                fail((error && error.message) || __('The translation stopped with an error.', 'automatic-translations-for-polylang'));
            }
        } finally {
            releaseTranslators();
            await releaseWidgets();
        }

        refs.forEach((ref) => setRows([ref], {
            state: 'error',
            error: invalid.has(ref) ? __('The translation did not keep the tags of this text.', 'automatic-translations-for-polylang') : __('This text could not be translated.', 'automatic-translations-for-polylang'),
        }));
        emit();
    };

    return {
        /**
         * Start the session and the loop. The lines that are already filled (the translated page, the memory) come with the answer.
         *
         * @param {string} provider The provider id.
         * @return {Promise<void>}
         */
        start: async (provider) => {
            state.phase = 'starting';
            emit();

            // The language pack of the built-in Translator may need the click that started this, so it is asked for now; the engine
            // uses the same translator later.
            if (['chrome-built-in-ai', 'edge-built-in-ai'].includes(provider)) {
                getTranslator(config.sourceLang, config.targetLang).catch(() => {});
            }

            const body = { provider, target_id: config.targetId, source_id: config.sourceId, target_lang: config.targetLang };

            let response;

            try {
                response = await post(config, 'start', body, controller.signal);
            } catch (error) {
                if (!controller.signal.aborted) {
                    fail(__('The connection to the server failed.', 'automatic-translations-for-polylang'));
                }

                return;
            }

            if (200 !== response.status) {
                fail(textOf(response, __('The translation could not be started.', 'automatic-translations-for-polylang')));
                return;
            }

            token = response.data.token;
            state.rows = response.data.rows.map((row) => ({ ...row, state: '' !== row.translation || '' === row.text.trim() ? 'filled' : 'waiting', error: '' }));
            state.phase = 'running';
            emit();

            await browserLoop(provider);

            if (!controller.signal.aborted && 'failed' !== state.phase) {
                state.phase = 'done';
                emit();
            }
        },

        /**
         * The data of Update Content for the cells that the user edited.
         *
         * @param {Object} edits Text by ref.
         * @return {Promise<{status: number, data: Object}>}
         */
        result: (edits) => post(config, 'result', { token, edits }, controller.signal),

        /**
         * The modal is closed: the requests in flight are stopped and the session is deleted.
         *
         * @return {void}
         */
        close: () => {
            controller.abort();

            if (token) {
                // The signal is already used, so this call has none; it is sent once and its answer is not needed.
                post(config, 'cancel', { token }).catch(() => {});
            }
        },
    };
};
