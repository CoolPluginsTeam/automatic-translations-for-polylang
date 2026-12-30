/**
 * The loop of the browser worker: take a waiting job from the server, translate its lines with the built-in Translator,
 * tell the server what is done now and then (which also keeps the lease), send the rest, and take the next job. A job is always
 * completed, failed or given back, so a stopped worker never leaves a job that only the lease can free.
 */
import * as api from './api';
import { createEngine, providersForThisTab, releaseWidgets } from './engines';
import { releaseTranslators, TranslatorError } from './translator';

// The tab sends what it has at most this often, and a heartbeat at least this often (the lease of the server is 120 s).
const PROGRESS_MIN_MS = 5 * 1000;
const HEARTBEAT_MS = 30 * 1000;
// Wait before a claim is tried again when another tab holds a job of this user.
const BUSY_WAIT_MS = 5 * 1000;
// Most claims in a row that a worker slot makes in one start.
const MAX_JOBS = 500;
// The built-in browser AI providers: a language pair that needs a click for its language pack is skipped while the other jobs go on.
const BUILT_IN_AI = ['chrome-built-in-ai', 'edge-built-in-ai'];

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// The jobs that this tab holds right now, keyed by job_id, so all of them are given back when the page is left.
const active = new Map();
let pageHideBound = false;
// Tracks the current/stopping worker run on this tab so a quick reopen waits for release() and widget cleanup before claiming.
let activeRun = null;

const bindPageHide = () => {
    if (pageHideBound) {
        return;
    }

    pageHideBound = true;

    // The page is being left: give every held job back at once with a beacon (it finishes after the page is gone), so the next tab does not wait for the lease.
    window.addEventListener('pagehide', () => {
        if (active.size > 0) {
            const sent = api.releaseOnLeave([...active.values()]);

            if (sent) {
                sent.catch(() => {});
            }
        }
    });
};

/**
 * Start a worker. It runs until nothing waits any more, it is stopped, or the browser can not translate.
 *
 * @param {Object}   options            Options.
 * @param {Function} options.onChange   Called when a job changed (a report, a close), so the screen can ask the server.
 * @param {Function} options.onGesture  Called with a message when the browser needs a click to download a language pack.
 * @param {Function} options.onError    Called with a message when the worker stops because of an error.
 * @param {number}   options.runId      Take only the jobs of this run (0, the default, takes the jobs of every run of the user).
 * @param {string[]} options.providers  The providers of the queue this tab takes (the default is what this browser can translate with).
 * @return {{stop: Function, done: Promise}} A handle: `stop()` gives the job back, `done` resolves when the worker ended.
 */
export const start = ({ onChange = () => {}, onGesture = () => {}, onError = () => {}, runId = 0, providers = providersForThisTab() } = {}) => {
    let stopped = false;
    let reportedStop = false;
    // Language pairs whose pack needs a click; their jobs wait while the other jobs go on.
    const skippedPairs = new Map();
    let signalStop = () => {};
    // Resolves when the worker is stopped, so a wait that never ends (a translator that does not start) can be left.
    const whenStopped = new Promise((resolve) => {
        signalStop = resolve;
    });

    bindPageHide();

    const previousRun = activeRun;

    const stopHandle = () => {
        stopped = true;
        signalStop('stopped');
    };

    const runSlot = async () => {
        for (let jobs = 0; jobs < MAX_JOBS && !stopped; jobs++) {
            let claimed;

            try {
                claimed = await api.claim(runId, providers, [...skippedPairs.values()]);
            } catch (error) {
                if (409 === error.status && 'atfpp_browser_busy' === error.code) {
                    await Promise.race([sleep(BUSY_WAIT_MS), whenStopped]);
                    jobs--;
                    continue;
                }

                if (!reportedStop) {
                    reportedStop = true;
                    onError(error.message);
                }

                stopHandle();
                break;
            }

            if (stopped) {
                if (claimed && claimed.claimed) {
                    await api.release(claimed).catch(() => {});
                }

                break;
            }

            if (!claimed || !claimed.claimed) {
                break;
            }

            const result = await runJob(claimed, () => stopped, onChange, whenStopped);

            onChange();

            if ('gesture' === result.stop && result.released && BUILT_IN_AI.includes(claimed.provider)) {
                const pair = [claimed.provider, claimed.from_lang, claimed.to_lang];
                const key = JSON.stringify(pair);

                if (!skippedPairs.has(key)) {
                    skippedPairs.set(key, pair);
                    onGesture(result.message, pair);
                }

                continue;
            }

            if ('gesture' === result.stop) {
                if (!reportedStop) {
                    reportedStop = true;
                    onGesture(result.message);
                }

                stopHandle();
                break;
            }

            if (result.stop) {
                break;
            }
        }
    };

    const run = async () => {
        if (previousRun) {
            await previousRun.catch(() => {});
        }

        if (stopped) {
            return;
        }

        try {
            await runSlot();
        } finally {
            releaseTranslators();
            await releaseWidgets();
        }
    };

    const done = run();
    const tracked = done.finally(() => {
        if (activeRun === tracked) {
            activeRun = null;
        }
    });

    activeRun = tracked;

    return {
        stop: stopHandle,
        retryPacks: () => skippedPairs.clear(),
        done,
    };
};

/**
 * Translate one claimed job.
 *
 * @param {Object}   job       The answer of `claim`.
 * @param {Function} isStopped Returns true once the worker was stopped.
 * @param {Function} onChange  Called after a report.
 * @param {Promise}  whenStopped Resolves when the worker is stopped.
 * @return {Promise<{stop: string, message: string}>} `stop` is empty when the worker may take the next job.
 */
const runJob = async (job, isStopped, onChange, whenStopped) => {
    active.set(job.job_id, job);

    const translated = {};
    let unsent = {};
    let lastReport = Date.now();
    let reporting = false;
    let ended = false;

    // What has been translated since the last report goes to the server (and the report keeps the lease).
    const report = async () => {
        if (reporting || ended) {
            return;
        }

        reporting = true;
        lastReport = Date.now();

        const delta = unsent;

        unsent = {};

        try {
            await api.progress(job, delta);
            onChange();
        } catch (error) {
            // The lines go back in the list; a lost job (409) is found at the next step.
            unsent = { ...delta, ...unsent };
        } finally {
            reporting = false;
        }
    };

    const heartbeat = setInterval(report, HEARTBEAT_MS);

    try {
        const engine = createEngine(job);

        try {
            const preparing = engine.prepare();

            // A wait that is left (the worker was stopped) must not end in an unhandled error later.
            preparing.catch(() => {});

            const ready = await Promise.race([preparing.then(() => 'ready'), whenStopped]);

            if ('stopped' === ready) {
                ended = true;
                await api.release(job).catch(() => {});

                return { stop: 'stopped', message: '' };
            }
        } catch (error) {
            if (error instanceof TranslatorError && 'gesture' === error.code) {
                let released = true;

                try {
                    await api.release(job);
                } catch (releaseError) {
                    // A cancelled job is gone; after any other failure the old stop keeps the job from being taken again at once.
                    released = Boolean(releaseError && 409 === releaseError.status);
                }

                return { stop: 'gesture', message: error.message, released };
            }

            await api.fail(job, error.message).catch(() => {});

            return { stop: '', message: error.message };
        }

        let lines = job.segments;
        let rounds = 0;

        // A translated line is kept for the next report; a line that is not fully translated ('') is not sent, so the server counts it as missing.
        const onLine = async (ref, text) => {
            if ('' !== text) {
                translated[ref] = text;
                unsent[ref] = text;
            }

            if (Date.now() - lastReport > PROGRESS_MIN_MS) {
                await report();
            }
        };

        while (true) {
            const outcome = await engine.translate(lines, { isStopped, onLine });

            if ('stopped' === outcome || isStopped()) {
                ended = true;
                clearInterval(heartbeat);
                await api.progress(job, unsent).catch(() => {});
                await api.release(job).catch(() => {});

                return { stop: 'stopped', message: '' };
            }

            ended = true;
            clearInterval(heartbeat);

            const answer = await api.complete(job, unsent);

            unsent = {};

            if ('retry' === answer.status && rounds < 2) {
                // A few lines were missing or wrong: only those are translated once more.
                rounds++;
                ended = false;
                lines = answer.segments || [];

                if (0 === lines.length) {
                    return { stop: '', message: '' };
                }

                continue;
            }

            return { stop: '', message: '' };
        }
    } catch (error) {
        ended = true;

        // A job that was cancelled or taken by another tab is not touched again.
        if (error && 409 === error.status) {
            return { stop: '', message: error.message };
        }

        const message = error instanceof TranslatorError ? error.message : String((error && error.message) || 'The translation stopped with an error.');

        await api.fail(job, message).catch(() => {});

        return { stop: '', message };
    } finally {
        clearInterval(heartbeat);
        active.delete(job.job_id);
    }
};
