/**
 * The calls of the browser worker to the queue routes `queue/browser/*`.
 */

const root = () => String(window.atfp_bulk_translate_object?.queueRouteUrl || '').replace(/\/+$/, '');
const nonce = () => window.atfp_bulk_translate_object?.nonce || '';

/**
 * An error of a call. `code` is the REST error code, `status` the HTTP status (0 when the server could not be reached).
 */
export class WorkerApiError extends Error {
    constructor(message, code = '', status = 0) {
        super(message);
        this.name = 'WorkerApiError';
        this.code = code;
        this.status = status;
    }
}

/**
 * Calls one route below `queue/browser/`.
 *
 * @param {string}  path      Route, for example `claim`.
 * @param {Object}  body      JSON body.
 * @param {boolean} keepalive Let the request finish while the page is closed (used for `release`).
 * @return {Promise<Object>} The answer.
 * @throws {WorkerApiError}
 */
const call = async (path, body = {}, keepalive = false) => {
    let response;

    try {
        response = await fetch(`${root()}/browser/${path}`, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce(),
            },
            body: JSON.stringify(body),
        });
    } catch (error) {
        throw new WorkerApiError('The server could not be reached.', 'network', 0);
    }

    let data = null;

    try {
        data = await response.json();
    } catch (error) {
        data = null;
    }

    if (!response.ok) {
        throw new WorkerApiError(
            data && 'string' === typeof data.message ? data.message : 'The request failed.',
            data && data.code ? String(data.code) : '',
            response.status
        );
    }

    return data || {};
};

export const claim = (runId = 0, providers = [], skipPairs = []) => call('claim', {
    ...(runId > 0 ? { run_id: runId } : {}),
    ...(providers.length > 0 ? { providers } : {}),
    ...(skipPairs.length > 0 ? {
        skip_pairs: skipPairs.map(([provider, source, target]) => ({
            provider,
            source_lang: source,
            target_lang: target,
        })),
    } : {}),
});

export const progress = (job, translations) => call('progress', { job_id: job.job_id, claim_token: job.claim_token, translations });

export const complete = (job, translations) => call('complete', { job_id: job.job_id, claim_token: job.claim_token, translations });

export const fail = (job, message) => call('fail', { job_id: job.job_id, claim_token: job.claim_token, message });

export const release = (job, keepalive = false) => call('release', { job_id: job.job_id, claim_token: job.claim_token }, keepalive);

/**
 * Give active jobs back while the page is being left. `sendBeacon` is the one call that every browser finishes after the page is
 * gone (older Firefox and Safari do not honor `keepalive`), but it can not set a header, so the nonce goes in the form body as
 * `_wpnonce`. When the browser has no `sendBeacon`, or refuses to queue the beacon, `keepalive` releases are used instead.
 *
 * @param {Object|Object[]} jobs The job or list of jobs that this tab holds (`job_id`, `claim_token`).
 * @return {Promise<*>|void} The answer of the `keepalive` release(s), or nothing when the beacon was queued.
 */
export const releaseOnLeave = (jobs) => {
    const list = (Array.isArray(jobs) ? jobs : [jobs]).filter((job) => job && job.job_id && job.claim_token);

    if (0 === list.length) {
        return undefined;
    }

    const body = new URLSearchParams();

    body.set('_wpnonce', nonce());
    list.forEach((job, index) => {
        body.set(`claims[${index}][job_id]`, String(job.job_id));
        body.set(`claims[${index}][claim_token]`, String(job.claim_token));
    });

    if ('function' === typeof navigator.sendBeacon && navigator.sendBeacon(`${root()}/browser/release-many`, body)) {
        return undefined;
    }

    return Promise.all(list.map((job) => release(job, true)));
};
