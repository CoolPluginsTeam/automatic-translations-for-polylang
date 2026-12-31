/**
 * The routes of the popup (`atfp-translate/v1/popup/*`). Every call carries the nonce of the REST API and may be stopped with a signal.
 *
 * @param {Object}      config The popup config: `restUrl` (the namespace url with a trailing slash) and `nonce`.
 * @param {string}      route  `start`, `translated`, `result` or `cancel`.
 * @param {Object}      body   The JSON body.
 * @param {AbortSignal} signal Stops the request (the modal was closed).
 * @return {Promise<{status: number, data: Object}>} The HTTP status and the decoded answer (an error answer has `code` and `message`).
 */
export const post = async (config, route, body, signal) => {
    const response = await fetch(`${config.restUrl}popup/${route}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
        body: JSON.stringify(body),
        signal,
    });

    let data = {};

    try {
        data = await response.json();
    } catch (error) {
        data = {};
    }

    return { status: response.status, data };
};
