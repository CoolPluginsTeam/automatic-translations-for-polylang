import React, { useEffect, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { queueRequest } from '../helper/queue-api';
import ErrorModalBox from '../components/error-modal-box';
import ChromeAiTranslator from '../components/translate-provider/local-ai/local-ai-translate';

// The poll gap (visible tab, hidden tab) and the most jobs of one status call for single jobs (the limit of the route).
const POLL_VISIBLE_MS = 3000;
const POLL_HIDDEN_MS = 10000;
const MAX_STATUS_IDS = 200;

const WORKING_STATES = ['writing', 'browser_run'];

// The built-in AI of the browser needs a language pack; the widgets of Google and Yandex do not.
const BUILT_IN_AI = ['chrome-built-in-ai', 'edge-built-in-ai'];
const isBrowserWaiting = (job) => 'browser_wait' === job.state && [...BUILT_IN_AI, 'google-translate', 'yandex-translate'].includes(job.provider);

const isClosed = (job) => ['done', 'done_warn', 'failed', 'cancelled', 'skipped'].includes(job.state);

/**
 * The chip of a job: its words, a colour kind and whether it shows a progress bar.
 *
 * @param {Object}  job    A job of the queue answer.
 * @param {boolean} queued True when the browser worker of this screen is running and will take the job after the one it works on.
 * @return {{text: string, kind: string, bar: boolean}}
 */
const chipOf = (job, queued = false) => {
    const state = job.state;

    if (WORKING_STATES.includes(state)) {
        const total = Number(job.segment_count) || 0;
        const done = Math.min(Number(job.segments_done) || 0, total);
        const text = total > 0
            ? sprintf(
                /* translators: 1: lines translated so far, 2: lines of the page. */
                __('Translating (%1$d of %2$d lines)', 'automatic-translations-for-polylang'),
                done,
                total
            )
            : __('Translating', 'automatic-translations-for-polylang');

        return { text, kind: 'primary', bar: true };
    }

    if ('browser_wait' === state) {
        // A tab that works on another job of the run is not missing: the job waits for its turn.
        if (queued) {
            return { text: __('Queued', 'automatic-translations-for-polylang'), kind: 'warning', bar: true };
        }

        return { text: __('Waiting for browser tab', 'automatic-translations-for-polylang'), kind: 'warning', bar: true };
    }

    if ('cancelling' === state) {
        return { text: __('Cancelling', 'automatic-translations-for-polylang'), kind: 'warning', bar: true };
    }

    if ('done' === state) {
        return { text: __('Done', 'automatic-translations-for-polylang'), kind: 'success', bar: false };
    }

    if ('done_warn' === state) {
        return { text: __('Done with warnings', 'automatic-translations-for-polylang'), kind: 'warning', bar: false };
    }

    if ('failed' === state) {
        return { text: __('Failed', 'automatic-translations-for-polylang'), kind: 'error', bar: false };
    }

    if ('cancelled' === state) {
        return { text: __('Cancelled', 'automatic-translations-for-polylang'), kind: 'warning', bar: false };
    }

    if ('skipped' === state) {
        return { text: __('Skipped', 'automatic-translations-for-polylang'), kind: 'warning', bar: false };
    }

    return { text: state, kind: 'warning', bar: false };
};

/**
 * Percent for the bar of a job that is still open.
 *
 * @param {Object} job A job of the queue answer.
 * @return {number}
 */
const percentOf = (job) => {
    const total = Number(job.segment_count) || 0;

    if (total < 1) {
        return 0;
    }

    return Math.max(0, Math.min(100, Math.round(((Number(job.segments_done) || 0) / total) * 100)));
};

/**
 * Elapsed time as a clock, for example 04:09 or 1:02:09.
 *
 * @param {number} total Seconds.
 * @return {string}
 */
const clockOf = (total) => {
    const pad = (value) => String(value).padStart(2, '0');
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const rest = total % 60;

    return hours > 0 ? `${hours}:${pad(minutes)}:${pad(rest)}` : `${pad(minutes)}:${pad(rest)}`;
};

/**
 * The elapsed time of the progress card. It has its own clock, so the second that passes re-renders only this text and not the whole
 * list of rows.
 *
 * @param {Object}  props         Props.
 * @param {number}  props.since   Time stamp (ms) of the first queued row, 0 when there is none.
 * @param {boolean} props.running Whether a run is open (the clock moves only then).
 * @param {string}  props.label   The text with a `%s` for the clock.
 * @return {string}
 */
const ElapsedText = ({ since, running, label }) => {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!running) {
            return undefined;
        }

        setNow(Date.now());
        const tick = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(tick);
    }, [running]);

    return sprintf(label, clockOf(since > 0 ? Math.max(0, Math.round((now - since) / 1000)) : 0));
};

/**
 * Time taken by a run, for example 16 min 59 sec.
 *
 * @param {number} total Seconds.
 * @return {string}
 */
const durationOf = (total) => {
    const minutes = Math.floor(total / 60);

    if (minutes < 1) {
        /* translators: %d: seconds. */
        return sprintf(__('%d sec', 'automatic-translations-for-polylang'), total);
    }

    /* translators: 1: minutes, 2: seconds. */
    return sprintf(__('%1$d min %2$d sec', 'automatic-translations-for-polylang'), minutes, total % 60);
};

/**
 * What the progress card says is going on now: the page and language of the row that is worked on.
 *
 * @param {Object|undefined} job    The row being translated or saved, else the next open row.
 * @param {boolean}          queued Whether the browser worker of this screen will take the row (see chipOf()).
 * @return {string}
 */
const activityOf = (job, queued = false) => {
    if (!job) {
        return __('Getting ready…', 'automatic-translations-for-polylang');
    }

    const title = job.source_title || __('Untitled', 'automatic-translations-for-polylang');
    const lang = String(job.target_lang || '').toUpperCase();

    if ('writing' === job.state) {
        /* translators: 1: page title, 2: language code, for example FR. */
        return sprintf(__('Saving %1$s (%2$s) to WordPress…', 'automatic-translations-for-polylang'), title, lang);
    }

    if (WORKING_STATES.includes(job.state)) {
        /* translators: 1: page title, 2: language code, for example FR. */
        return sprintf(__('Translating %1$s (%2$s)…', 'automatic-translations-for-polylang'), title, lang);
    }

    /* translators: 1: row status, for example Queued, 2: page title, 3: language code. */
    return sprintf(__('%1$s: %2$s (%3$s)', 'automatic-translations-for-polylang'), chipOf(job, queued).text, title, lang);
};

/**
 * Title of a page for a row that the server did not make a job of. The list table already shows it.
 *
 * @param {number} id A page of the selection.
 * @return {string}
 */
const listTitle = (id) => {
    const node = document.querySelector(`#post-${id} .row-title`);
    const text = node && node.textContent ? node.textContent.trim() : '';

    return text || sprintf(
        /* translators: %d: id of a page. */
        __('Item %d', 'automatic-translations-for-polylang'),
        id
    );
};

const invalidMessage = (reason) => {
    switch (reason) {
        case 'trashed':
            return __('Skipped: this page is in the Trash.', 'automatic-translations-for-polylang');
        case 'no_language':
            return __('Skipped: this page has no language.', 'automatic-translations-for-polylang');
        default:
            return __('Skipped: this page was not found.', 'automatic-translations-for-polylang');
    }
};

/**
 * The progress screen of the queue. It starts a run for the page of the selection and follows it with `queue/status` until nothing is
 * open. The tab of this screen translates the jobs (the browser worker); closing the screen gives the job that is in work back to the
 * queue with the lines that are done, and the translation goes on when the page is translated again.
 *
 * @param {Object}   props                   Props.
 * @param {string}   props.prefix            Class prefix of the bulk modal.
 * @param {Function} props.onDestory         Closes the modal.
 * @param {Array}    props.postIds           Pages of the selection.
 * @param {Array}    props.selectedLanguages Target languages.
 * @param {string}   props.provider          Provider id of the queue (`chrome-built-in-ai`, `edge-built-in-ai`, `google-translate`, `yandex-translate`).
 * @param {Function} props.onProRequired     Shows the Pro screen, with its reason (`unsupported-editor` or `retranslate`).
 */
const QueueStatus = ({ prefix, onDestory, postIds = [], selectedLanguages = [], provider = '', onProRequired = () => {} }) => {
    const languageObject = window.atfp_bulk_translate_object?.languageObject || {};
    const [phase, setPhase] = useState('loading'); // loading, ready, error.
    const [errorMessage, setErrorMessage] = useState('');
    const [jobs, setJobs] = useState({});
    const [runs, setRuns] = useState({});
    const [notes, setNotes] = useState([]);
    const [offline, setOffline] = useState(false);
    const runIdsRef = useRef([]);
    // Jobs of this screen that belong to another run (a page that was already queued): only these jobs are followed, not their whole run.
    const extraJobIdsRef = useRef([]);
    const timerRef = useRef(null);
    const pollBusyRef = useRef(false);
    const pollAgainRef = useRef(false);
    const aliveRef = useRef(true);
    // The browser worker of this screen, whether it was stopped by an error, and a click that the browser asks for.
    const workerRef = useRef(null);
    const workerBlockedRef = useRef(false);
    // The run that this screen started: its waiting jobs are translated first.
    const ownRunRef = useRef(0);
    // The run that the browser worker takes (0: every run of the user), so a row of another run is not called queued.
    const workerRunRef = useRef(0);
    const [missingPacks, setMissingPacks] = useState([]);
    // The open "Error Details" of a row: the message (HTML) and whether a click can download the language pack.
    const [detail, setDetail] = useState(null);
    // The "Cancel all" button: true while its call runs, so it can not be clicked twice.
    const [cancellingAll, setCancellingAll] = useState(false);

    const mergeJobs = (list) => {
        if (!Array.isArray(list) || list.length < 1) {
            return;
        }

        setJobs((previous) => {
            const next = { ...previous };

            list.forEach((job) => {
                next[job.job_id] = job;
            });

            return next;
        });
    };

    const poll = async () => {
        // Browser updates and buttons also ask for the status: follow the running poll with one more, never in parallel.
        if (pollBusyRef.current) {
            pollAgainRef.current = true;
            return;
        }

        pollBusyRef.current = true;

        try {
            clearTimeout(timerRef.current);

            const ids = runIdsRef.current;
            const extraIds = extraJobIdsRef.current;

            if (ids.length < 1 && extraIds.length < 1) {
                return;
            }

            const requests = ids.map((id) => queueRequest('status', { query: { run_id: id } }).catch(() => null));

            for (let i = 0; i < extraIds.length; i += MAX_STATUS_IDS) {
                requests.push(queueRequest('status', { query: { job_ids: extraIds.slice(i, i + MAX_STATUS_IDS) } }).catch(() => null));
            }

            const answers = await Promise.all(requests);

            if (!aliveRef.current) {
                return;
            }

            const good = answers.filter(Boolean);

            setOffline(good.length < 1);

            const nextRuns = {};
            const list = [];

            good.forEach((answer) => {
                if (answer.run) {
                    nextRuns[answer.run.run_id] = answer.run;
                }

                list.push(...(answer.jobs || []));
            });

            setRuns((previous) => ({ ...previous, ...nextRuns }));
            mergeJobs(list);

            // An answer for single jobs has no run counters, so its open jobs keep the polling going too.
            const open = good.length < 1 || Object.values(nextRuns).some((run) => run.open > 0) || list.some((job) => !isClosed(job));

            if (open) {
                timerRef.current = setTimeout(poll, document.hidden ? POLL_HIDDEN_MS : POLL_VISIBLE_MS);
            }
        } finally {
            pollBusyRef.current = false;

            if (pollAgainRef.current) {
                pollAgainRef.current = false;

                if (aliveRef.current) {
                    poll();
                }
            }
        }
    };

    const needsLanguagePack = (job) => isBrowserWaiting(job) && BUILT_IN_AI.includes(job.provider) && missingPacks.some(
        (pack) => pack.all || (pack.pair[0] === job.provider && pack.pair[1] === job.source_lang && pack.pair[2] === job.target_lang)
    );

    /**
     * Whether the browser worker of this screen is running and will take a job that waits for a tab: its run is the one of the worker (or
     * the worker takes every run), and this tab can translate with the provider of the job. Such a job is queued behind the one in work.
     *
     * @param {Object} job A job of the queue answer.
     * @return {boolean}
     */
    const tabTakes = (job) => {
        const worker = window.ATFPP_BrowserWorker;

        if (!workerRef.current || workerBlockedRef.current || !worker || !isBrowserWaiting(job) || needsLanguagePack(job)) {
            return false;
        }

        return (0 === workerRunRef.current || job.run_id === workerRunRef.current) && worker.providers().includes(job.provider);
    };

    /**
     * Start the browser worker when a job that a tab translates is waiting. One worker runs at a time; it takes the jobs one after the other.
     */
    const startWorker = () => {
        const worker = window.ATFPP_BrowserWorker;

        if (!worker || workerRef.current || workerBlockedRef.current || !aliveRef.current) {
            return;
        }

        const ownRunWaits = ownRunRef.current > 0 && Object.values(jobs).some((job) => isBrowserWaiting(job) && job.run_id === ownRunRef.current);

        workerRunRef.current = ownRunWaits ? ownRunRef.current : 0;

        const handle = worker.start({
            runId: workerRunRef.current,
            onChange: () => {
                if (aliveRef.current) {
                    poll();
                }
            },
            onGesture: (message, pair) => {
                if (aliveRef.current) {
                    setMissingPacks((previous) => [...previous, { message, pair, all: !pair }]);
                }
            },
            onError: (message) => {
                workerBlockedRef.current = true;

                if (aliveRef.current) {
                    setNotes((previous) => [...previous, { title: '', language: '', message, failed: true }]);
                }
            },
        });

        workerRef.current = handle;

        handle.done.then(() => {
            workerRef.current = null;

            if (aliveRef.current) {
                poll();
            }
        });
    };

    /**
     * The click that the browser asked for (to download a language pack): the packs are got ready inside the click, then the worker goes on.
     */
    const continueTranslating = () => {
        const worker = window.ATFPP_BrowserWorker;
        const pairs = {};

        // Only the built-in AI needs a language pack; the widgets of Google and Yandex need no click.
        Object.values(jobs).filter((job) => isBrowserWaiting(job) && BUILT_IN_AI.includes(job.provider)).forEach((job) => {
            pairs[job.source_lang] = (pairs[job.source_lang] || []).concat(job.target_lang);
        });

        Object.keys(pairs).forEach((from) => worker.warmUp(from, pairs[from]));
        // Other languages may still be translating: that worker takes the downloaded languages as well.
        if (workerRef.current && workerRef.current.retryPacks) {
            workerRef.current.retryPacks();
        }
        workerBlockedRef.current = false;
        setMissingPacks([]);
        setDetail(null);
    };

    const startRun = async () => {
        const pages = postIds.map((id) => Number(id)).filter((id) => id > 0);
        let answer;

        try {
            answer = await queueRequest('start', {
                method: 'POST',
                body: { post_ids: pages, languages: selectedLanguages, provider },
            });
        } catch (error) {
            setErrorMessage(error.message);
            setPhase('error');
            return;
        }

        // Closing the modal never stops a translation: the jobs wait in the queue for a tab.
        if (!aliveRef.current) {
            return;
        }

        const started = answer.jobs || [];
        const extra = [];

        (answer.forbidden || []).forEach((postId) => {
            extra.push({
                title: listTitle(postId),
                language: '',
                message: __('Skipped: you are not allowed to translate this page.', 'automatic-translations-for-polylang'),
            });
        });

        (answer.invalid || []).forEach((item) => {
            extra.push({
                title: listTitle(item.post_id),
                language: '',
                message: invalidMessage(item.reason),
            });
        });

        // Nothing is translated: an editor that only Pro reads, or a page that has every translation already (Pro translates it again).
        if (started.length < 1 && 0 === extra.length) {
            if ((answer.unsupported_editor || []).length > 0) {
                onProRequired('unsupported-editor');
                return;
            }

            if ((answer.already_translated || []).length > 0) {
                onProRequired('retranslate');
                return;
            }
        }

        const runId = Number(answer.run_id) || 0;

        mergeJobs(started);
        setNotes(extra);
        ownRunRef.current = runId;

        // Only this run is followed. A page that was already queued in another run is followed as that single job, not with its whole run.
        runIdsRef.current = runId > 0 ? [runId] : [];
        extraJobIdsRef.current = started
            .filter((job) => job.run_id > 0 && job.run_id !== runId)
            .map((job) => job.job_id);
        setPhase('ready');
        poll();
    };

    useEffect(() => {
        aliveRef.current = true;
        startRun();

        return () => {
            aliveRef.current = false;
            clearTimeout(timerRef.current);

            // Closing the screen gives the job that is being translated back to the queue (its lines are saved).
            if (workerRef.current) {
                workerRef.current.stop();
            }
        };
    }, []);

    // A job that waits for the tab starts the worker.
    useEffect(() => {
        if (0 === missingPacks.length && Object.values(jobs).some(isBrowserWaiting)) {
            startWorker();
        }
    }, [jobs, missingPacks]);

    const cancelJob = async (jobId) => {
        try {
            const answer = await queueRequest('cancel', { method: 'POST', body: { job_ids: [jobId] } });

            mergeJobs(answer.jobs);
        } catch (error) {
            setNotes((previous) => [...previous, { title: '', language: '', message: error.message, failed: true }]);
        }

        poll();
    };

    // Cancel every translation of the modal that is still running or waiting, in one call (the same cancel as the row buttons).
    const cancelAll = async () => {
        if (!window.confirm(__('Cancel all translations in this window that are running or waiting?', 'automatic-translations-for-polylang'))) {
            return;
        }

        setCancellingAll(true);

        try {
            if (ownRunRef.current > 0) {
                const answer = await queueRequest('cancel', { method: 'POST', body: { run_id: ownRunRef.current } });

                mergeJobs(answer.jobs);
            }
        } catch (error) {
            setNotes((previous) => [...previous, { title: '', language: '', message: error.message, failed: true }]);
        }

        setCancellingAll(false);
        poll();
    };

    const list = Object.values(jobs).sort((a, b) => a.job_id - b.job_id);
    const openJobs = list.filter((job) => !isClosed(job)).length;
    // The heading word counts the rows that are on the screen, so it is right as soon as the rows are (no wait for the run counters).
    const count = (state) => list.filter((job) => state === job.state).length;
    const totals = { done: count('done'), warned: count('done_warn'), failed: count('failed'), skipped: count('skipped'), cancelled: count('cancelled') };

    totals.skipped += notes.filter((note) => !note.failed).length;
    totals.failed += notes.filter((note) => note.failed).length;

    // The rows on the screen decide first (a row that was just cancelled must not keep the heading on "In Progress" until the next poll);
    // the counters of the runs only decide while no row is known yet.
    const running = 'ready' === phase && (openJobs > 0 || (0 === list.length && Object.values(runs).some((run) => run.open > 0)));
    const finished = 'ready' === phase && !running;

    const hasAnything = list.length > 0 || notes.length > 0;
    const allDone = totals.done > 0 && 0 === totals.warned + totals.failed + totals.skipped + totals.cancelled;

    // The word after "AI Translation" (Completed only when every row is done).
    let statusWord = __('Status', 'automatic-translations-for-polylang');

    if ('ready' !== phase) {
        statusWord = __('Pending', 'automatic-translations-for-polylang');
    } else if (!running && !allDone) {
        statusWord = __('Finished', 'automatic-translations-for-polylang');
    }

    if (running) {
        statusWord = __('In Progress', 'automatic-translations-for-polylang');
    } else if (allDone && 'ready' === phase) {
        statusWord = __('Completed', 'automatic-translations-for-polylang');
    }

    // The overall bar: a closed row counts 100, an open row the share of its lines (never 100 before it is closed).
    const overall = list.length > 0
        ? list.reduce((sum, job) => sum + (isClosed(job) ? 100 : Math.min(99, percentOf(job))), 0) / list.length
        : 0;

    // The cards at the end of a run: rows done, cancelled and failed rows, pages, characters (when the queue sends them), time from the first queue to the last close.
    const pageIds = [...new Set(list.map((job) => `${job.run_id}-${job.source_id}`))];
    const rowsDone = list.filter((job) => ['done', 'done_warn'].includes(job.state)).length;
    const stamp = (value) => Date.parse(`${String(value).replace(' ', 'T')}Z`);
    const queuedAt = list.map((job) => stamp(job.queued_at)).filter((value) => value > 0);
    const closedAt = list.map((job) => stamp(job.closed_at)).filter((value) => value > 0);
    const seconds = queuedAt.length > 0 && closedAt.length > 0 ? Math.max(0, Math.round((Math.max(...closedAt) - Math.min(...queuedAt)) / 1000)) : 0;
    const hasChars = list.some((job) => undefined !== job.char_count);
    const chars = list.reduce((sum, job) => sum + (Number(job.char_count) || 0), 0);

    // The progress card: the row being worked on (else the next open one), pages with every row closed, time since the first queue.
    const activeJob = list.find((job) => WORKING_STATES.includes(job.state)) || list.find((job) => !isClosed(job) && !needsLanguagePack(job)) || list.find((job) => !isClosed(job));
    const activity = activityOf(activeJob, activeJob ? tabTakes(activeJob) : false);
    const pagesClosed = pageIds.filter((key) => list.filter((job) => `${job.run_id}-${job.source_id}` === key).every(isClosed)).length;

    // The word for what is translated (Pages, Posts, or the label of a custom post type), as Step 1 already uses it.
    const typeLabel = window.atfp_bulk_translate_object?.post_label || __('Pages', 'automatic-translations-for-polylang');
    const firstQueued = queuedAt.length > 0 ? Math.min(...queuedAt) : 0;

    /*
     * The list is reloaded when the modal is closed after a finished run, so the new translations are in it (and the list is
     * filtered to the language when there is only one).
     */
    const closeModal = (event) => {
        onDestory(event);

        if (!finished || rowsDone < 1) {
            return;
        }

        const langs = [...new Set(list.filter((job) => ['done', 'done_warn'].includes(job.state)).map((job) => job.target_lang))];
        const params = new URLSearchParams(window.location.search);

        if (1 === langs.length) {
            params.set('lang', langs[0]);
            params.set('orderby', 'date');
            params.set('order', 'desc');
        }

        window.location.href = `${window.location.href.split('?')[0]}?${params.toString()}`;
    };

    const groupClosed = (job) => list.filter((other) => other.run_id === job.run_id && other.source_id === job.source_id).every(isClosed);

    /**
     * The "Error Details" for the built-in AI of the browser: what is wrong with the language pair and what to do (the browser is not
     * supported, the language is not offered, the language pack is not installed). Nothing is downloaded here.
     *
     * @param {Object}  job  A job of the queue answer.
     * @param {boolean} pack Whether a click on "Download and continue" can get the language pack.
     */
    const openDetails = async (job, pack) => {
        const target = languageObject[job.target_lang]?.name || job.target_lang;
        const source = languageObject[job.source_lang]?.name || job.source_lang;
        // The status call failed (see `offline`): an open row says so in its own Error Details, the screen has no notice for it.
        const lost = offline && !pack && !isClosed(job);
        let message = lost ? __('The server could not be reached. Trying again…', 'automatic-translations-for-polylang') : job.message || (missingPacks[0] ? missingPacks[0].message : '');

        // The text of the server is shown as text, never as HTML.
        const holder = document.createElement('div');

        holder.textContent = message;
        message = `<div class="${prefix}-error-html">${holder.innerHTML}</div>`;

        try {
            if (lost || ['skipped', 'cancelled'].includes(job.state) || !BUILT_IN_AI.includes(job.provider)) {
                throw new Error('text');
            }

            const status = await ChromeAiTranslator.languageSupportedStatus(job.source_lang, job.target_lang, target, source, () => {}, true);

            if (status && true !== status && status.html) {
                message = status.html;
            }
        } catch (error) {
            // The text of the job stays.
        }

        if (pack) {
            const intro = document.createElement('div');

            intro.textContent = sprintf(
                /* translators: 1: translation provider, 2: target language. */
                __('%1$s language pack for %2$s is not downloaded yet.', 'automatic-translations-for-polylang'),
                'edge-built-in-ai' === job.provider ? 'Edge Built-in AI' : 'Chrome Built-in AI',
                target
            );
            setDetail({ message: jQuery('<div>').append(intro).append(message), pack });
            return;
        }

        setDetail({ message, pack });
    };

    const renderJob = (job, first) => {
        const chip = chipOf(job, tabTakes(job));
        const flag = languageObject[job.target_lang]?.flag;
        const working = WORKING_STATES.includes(job.state);
        const percent = percentOf(job);
        const finishedRow = ['done', 'done_warn'].includes(job.state);
        // The built-in AI of the browser needs a click to download a language pack.
        const needsPack = needsLanguagePack(job);
        // Errors and the reasons of skipped or cancelled rows open in the Error Details dialog.
        const hasDetails = needsPack || ['failed', 'skipped'].includes(job.state) || ('cancelled' === job.state && Boolean(job.message)) || (offline && !isClosed(job));
        const warnings = Array.isArray(job.warnings) ? job.warnings : [];
        // A line with reason `format` was translated but lost its bold or italic styling; the others stayed in the source language.
        const styleLost = warnings.filter((warning) => warning && 'format' === warning.reason).length;
        const untranslated = warnings.length - styleLost;
        const postLabel = window.atfp_bulk_translate_object?.post_label_singular || window.atfp_bulk_translate_object?.post_label || '';
        const lines = Number(job.segment_count) || 0;
        const linesDone = Math.min(Number(job.segments_done) || 0, lines);

        return (
            <div className={`${prefix}-status-inner-item`} key={job.job_id}>
                {first && (
                    <div className={`${prefix}-status-parent-post-title ${prefix}-status-group-title`}>
                        <span className={`dashicons dashicons-media-document ${prefix}-group-icon`} aria-hidden="true"></span>
                        <span className={`${prefix}-group-name`}>{job.source_title || __('Untitled', 'automatic-translations-for-polylang')}</span>
                        <span className={`${prefix}-group-id`}>#{job.source_id}</span>
                    </div>
                )}
                <div className={`${prefix}-status-target-post`}>
                    <div className={`${prefix}-status-target-post-flag`}>
                        {flag && <img src={flag} width="20" alt={job.target_lang} />}
                        <span>{job.target_language || job.target_lang}</span>
                    </div>
                    <div className={`${prefix}-status-target-post-status`}>
                        {working ? (
                            <div className={`${prefix}-row-progress`} role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={percent} aria-label={chip.text}>
                                <div className={`${prefix}-row-progress-top`}>
                                    <strong>{'writing' === job.state ? __('Saving…', 'automatic-translations-for-polylang') : __('Translating…', 'automatic-translations-for-polylang')}</strong>
                                    {lines > 0 && (
                                        <span className={`${prefix}-row-progress-lines`}>
                                            {sprintf(
                                                /* translators: 1: lines translated so far, 2: lines of the page. */
                                                __('%1$d of %2$d lines', 'automatic-translations-for-polylang'),
                                                linesDone,
                                                lines
                                            )}
                                        </span>
                                    )}
                                </div>
                                <div className={`${prefix}-row-progress-track`}>
                                    <div className={`${prefix}-row-progress-fill`} style={{ width: `${percent}%` }}></div>
                                </div>
                            </div>
                        ) : (
                            <span className={chip.kind}>{chip.text}</span>
                        )}
                    </div>
                    <div className={`${prefix}-status-target-post-title`} style={{ gridColumn: 'span 2' }}>
                        {finishedRow && job.view_url && (
                            <a
                                href={job.view_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={`${prefix}-open-btn button button-primary`}
                                title={job.target_title || job.source_title}
                            >
                                <span className="dashicons dashicons-external" aria-hidden="true"></span>
                                {__('Open', 'automatic-translations-for-polylang')}
                            </a>
                        )}
                        {!finishedRow && !working && !isClosed(job) && <div className={`${prefix}-progress-skeleton short`} style={{ marginInline: 'auto' }}></div>}
                    </div>
                    <div className={`${prefix}-status-target-post-actions`}>
                        {finishedRow && job.edit_url && (
                            groupClosed(job) ? (
                                <a
                                    href={job.edit_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className={`${prefix}-review-btn button`}
                                    title={sprintf(__('Open the translated %s for review', 'automatic-translations-for-polylang'), postLabel)}
                                >
                                    <span className="dashicons dashicons-edit" aria-hidden="true"></span>
                                    {__('Review', 'automatic-translations-for-polylang')}
                                </a>
                            ) : (
                                <button
                                    type="button"
                                    className={`${prefix}-review-btn button disabled`}
                                    disabled
                                    title={sprintf(__('Please wait until all translations for this %s are complete before reviewing.', 'automatic-translations-for-polylang'), postLabel)}
                                >
                                    <span className="dashicons dashicons-edit" aria-hidden="true"></span>
                                    {__('Review', 'automatic-translations-for-polylang')}
                                </button>
                            )
                        )}
                        {hasDetails && (
                            <button type="button" className={`${prefix}-status-error-button`} onClick={() => openDetails(job, needsPack)}>
                                {__('Error Details', 'automatic-translations-for-polylang')}
                            </button>
                        )}
                        {job.can_cancel && (
                            <button type="button" className={`${prefix}-review-btn button`} onClick={() => cancelJob(job.job_id)}>{__('Cancel', 'automatic-translations-for-polylang')}</button>
                        )}
                    </div>
                </div>
                {'done_warn' === job.state && warnings.length > 0 && (
                    <details className={`${prefix}-queue-message`}>
                        <summary>
                            {untranslated > 0 && sprintf(
                                /* translators: %d: number of lines that stayed in the source language. */
                                _n('%d line was left untranslated.', '%d lines were left untranslated.', untranslated, 'automatic-translations-for-polylang'),
                                untranslated
                            )}
                            {untranslated > 0 && styleLost > 0 && ' '}
                            {styleLost > 0 && sprintf(
                                /* translators: %d: number of translated lines that lost their bold or italic styling. */
                                _n('%d line lost its bold or italic styling.', '%d lines lost their bold or italic styling.', styleLost, 'automatic-translations-for-polylang'),
                                styleLost
                            )}
                        </summary>
                        <ul>
                            {warnings.slice(0, 20).map((warning, index) => (
                                <li key={`${job.job_id}-${index}`}>{warning.label ? `${warning.label}: ` : ''}{warning.excerpt}</li>
                            ))}
                        </ul>
                    </details>
                )}
            </div>
        );
    };

    // One title bar for the page of the run, then its languages (in the order of the run).
    const seen = new Set();
    const rows = list.map((job) => {
        const key = `${job.run_id}-${job.source_id}`;
        const first = !seen.has(key);

        seen.add(key);

        return { job, first };
    });

    if ('error' === phase) {
        return (
            <ErrorModalBox message={errorMessage} onClose={onDestory} Title={__('AI Translation Error', 'automatic-translations-for-polylang')} prefix={prefix} />
        );
    }

    return (
        <>
            <div id={`${prefix}-status-modal-container`} className="notranslate" translate="no">
                <div className={`${prefix}-header`}>
                    <div className={`${prefix}-modal-header-inner`}>
                        <span className={`${prefix}-step-label`}>{__('STEP 2 OF 2', 'automatic-translations-for-polylang')}</span>
                        <h2 className={`${prefix}-bulk-status-heading ${running ? 'running' : 'completed'}`}>
                            {sprintf(__('AI Translation %s', 'automatic-translations-for-polylang'), statusWord)}
                            {running && <span className={`${prefix}-bulk-status-running`}></span>}
                        </h2>
                    </div>
                    <button type="button" aria-label={__('Close', 'automatic-translations-for-polylang')} className={`${prefix}-modal-close`} onClick={closeModal}>&times;</button>
                </div>

                {'loading' === phase && (
                    <>
                        <div className={`${prefix}-progress-skeleton`}></div>
                        <div className={`${prefix}-status-table-container`}>
                            <div className={`${prefix}-status-inner`}>
                                {postIds.map((postId) => (
                                    <div className={`${prefix}-status-inner-item`} key={postId}>
                                        <div className={`${prefix}-status-parent-post-title`}>
                                            <div className={`${prefix}-progress-skeleton`} style={{ maxWidth: '80px', marginBottom: '0px' }}></div>
                                        </div>
                                        <div className={`${prefix}-status-target-post`}>
                                            <div className={`${prefix}-status-target-post-flag`}>
                                                <div className={`${prefix}-progress-skeleton`} style={{ maxWidth: '80px', marginBottom: '0px' }}></div>
                                            </div>
                                            <div className={`${prefix}-status-target-post-status`}>
                                                <div className={`${prefix}-progress-skeleton`} style={{ maxWidth: '80px', marginBottom: '0px' }}></div>
                                            </div>
                                            <div className={`${prefix}-status-target-post-title`} style={{ gridColumn: 'span 2' }}>
                                                <div className={`${prefix}-progress-skeleton`} style={{ maxWidth: '80px', marginInline: 'auto', marginBottom: '0px' }}></div>
                                            </div>
                                            <div className={`${prefix}-status-target-post-actions`}>
                                                <div className={`${prefix}-progress-skeleton`} style={{ maxWidth: '80px', marginBottom: '0px' }}></div>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </>
                )}

                {'ready' === phase && hasAnything && (
                    <>
                        {running && list.length > 0 && (
                            <div className={`${prefix}-progress-card`}>
                                <div className={`${prefix}-progress-card-main`}>
                                    <p className={`${prefix}-progress-card-activity`} title={activity}>{activity}</p>
                                    <div className={`${prefix}-progress-card-bar`} role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={Math.round(overall)}>
                                        <div className={`${prefix}-progress-card-fill`} style={{ width: `${overall.toFixed(1)}%` }}>
                                            <span>{`${Math.round(overall)}%`}</span>
                                        </div>
                                    </div>
                                </div>
                                <div className={`${prefix}-progress-card-meta`}>
                                    <span className={`${prefix}-progress-card-pages`}>
                                        <span className="dashicons dashicons-media-default" aria-hidden="true"></span>
                                        {sprintf(
                                            /* translators: 1: items finished, 2: items of the run, 3: label of the content being translated, for example "Posts". */
                                            __('%1$d / %2$d %3$s', 'automatic-translations-for-polylang'),
                                            pagesClosed,
                                            pageIds.length,
                                            typeLabel
                                        )}
                                    </span>
                                    <span className={`${prefix}-progress-card-time`}>
                                        <span className="dashicons dashicons-clock" aria-hidden="true"></span>
                                        <ElapsedText
                                            since={firstQueued}
                                            running={running}
                                            /* translators: %s: elapsed time, for example 04:09. */
                                            label={__('%s elapsed', 'automatic-translations-for-polylang')}
                                        />
                                    </span>
                                </div>
                            </div>
                        )}
                        {finished && list.length > 0 && (
                            <div className={`${prefix}-result-cards`}>
                                <div className={`${prefix}-result-card success`}>
                                    <span className="dashicons dashicons-yes-alt" aria-hidden="true"></span>
                                    <div>
                                        <span className={`${prefix}-result-card-label`}>{__('Completed', 'automatic-translations-for-polylang')}</span>
                                        <strong className={`${prefix}-result-card-value`}>{rowsDone}</strong>
                                    </div>
                                </div>
                                <div className={`${prefix}-result-card error`}>
                                    <span className="dashicons dashicons-dismiss" aria-hidden="true"></span>
                                    <div>
                                        <span className={`${prefix}-result-card-label`}>{__('Cancelled/Failed', 'automatic-translations-for-polylang')}</span>
                                        <strong className={`${prefix}-result-card-value`}>{totals.cancelled + count('failed')}</strong>
                                    </div>
                                </div>
                                <div className={`${prefix}-result-card info`}>
                                    <span className="dashicons dashicons-media-default" aria-hidden="true"></span>
                                    <div>
                                        <span className={`${prefix}-result-card-label`}>{sprintf(__('Total %s', 'automatic-translations-for-polylang'), typeLabel)}</span>
                                        <strong className={`${prefix}-result-card-value`}>{pageIds.length}</strong>
                                    </div>
                                </div>
                                {hasChars && (
                                    <div className={`${prefix}-result-card info`}>
                                        <span className="dashicons dashicons-translation" aria-hidden="true"></span>
                                        <div>
                                            <span className={`${prefix}-result-card-label`}>{__('Total Characters', 'automatic-translations-for-polylang')}</span>
                                            <strong className={`${prefix}-result-card-value`}>{chars.toLocaleString()}</strong>
                                        </div>
                                    </div>
                                )}
                                <div className={`${prefix}-result-card time`}>
                                    <span className="dashicons dashicons-clock" aria-hidden="true"></span>
                                    <div>
                                        <span className={`${prefix}-result-card-label`}>{__('Time Taken', 'automatic-translations-for-polylang')}</span>
                                        <strong className={`${prefix}-result-card-value`}>{durationOf(seconds)}</strong>
                                    </div>
                                </div>
                            </div>
                        )}
                        <div className={`${prefix}-status-table-container`}>
                            <div className={`${prefix}-status-inner`}>
                                {list.length > 0 && (
                                    <div className={`${prefix}-status-header-container`}>
                                        <div className={`${prefix}-status-flag-th`}>
                                            <span className={`${prefix}-status-header-label`}>{__('Source Title', 'automatic-translations-for-polylang')}</span>
                                        </div>
                                        <div className={`${prefix}-status-status-th`}>
                                            <span className={`${prefix}-status-header-label`}>{__('Status', 'automatic-translations-for-polylang')}</span>
                                        </div>
                                        <div className={`${prefix}-status-title-th`}>
                                            <span className={`${prefix}-status-header-label`}>{__('Preview', 'automatic-translations-for-polylang')}</span>
                                        </div>
                                        <div className={`${prefix}-status-actions-th`}>
                                            <span className={`${prefix}-status-header-label`}>{__('Open Editor', 'automatic-translations-for-polylang')}</span>
                                        </div>
                                    </div>
                                )}
                                {rows.map(({ job, first }) => renderJob(job, first))}
                                {notes.map((note, index) => (
                                    <div className={`${prefix}-status-inner-item`} key={`note-${index}`}>
                                        {note.title && <div className={`${prefix}-status-parent-post-title`}>{note.title}</div>}
                                        <div className={`${prefix}-status-target-post`}>
                                            <div className={`${prefix}-status-target-post-flag`}>{note.language}</div>
                                            <div className={`${prefix}-status-target-post-status`}>
                                                <span className={note.failed ? 'error' : 'warning'}>
                                                    {note.failed ? __('Failed', 'automatic-translations-for-polylang') : __('Skipped', 'automatic-translations-for-polylang')}
                                                </span>
                                            </div>
                                            <div className={`${prefix}-status-target-post-title`} style={{ gridColumn: 'span 2' }}></div>
                                            <div className={`${prefix}-status-target-post-actions`}>
                                                <button type="button" className={`${prefix}-status-error-button`} onClick={() => openDetails({ state: note.failed ? 'failed' : 'skipped', target_lang: '', source_lang: '', message: note.message }, false)}>
                                                    {__('Error Details', 'automatic-translations-for-polylang')}
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                        <div className={`${prefix}-status-footer`}>
                            {running && list.filter((job) => job.can_cancel).length > 1 && (
                                <button type="button" className={`${prefix}-cancel-all-btn button`} disabled={cancellingAll} onClick={cancelAll}>
                                    {cancellingAll ? __('Cancelling…', 'automatic-translations-for-polylang') : __('Cancel all', 'automatic-translations-for-polylang')}
                                </button>
                            )}
                            <button type="button" className={`${prefix}-done-btn button button-primary`} onClick={closeModal}>{__('Done', 'automatic-translations-for-polylang')}</button>
                        </div>
                    </>
                )}
            </div>
            {detail && (
                <ErrorModalBox message={detail.message} onClose={() => setDetail(null)} Title={__('AI Translation Error', 'automatic-translations-for-polylang')} prefix={prefix}>
                    {detail.pack && (
                        <button type="button" className="button button-primary" onClick={continueTranslating}>{__('Download and continue', 'automatic-translations-for-polylang')}</button>
                    )}
                </ErrorModalBox>
            )}
        </>
    );
};

export default QueueStatus;
