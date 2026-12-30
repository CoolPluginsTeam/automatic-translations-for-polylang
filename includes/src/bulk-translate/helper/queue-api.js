import { __ } from '@wordpress/i18n';

/**
 * Small client for the background queue routes (`atfp-translate/v1/queue/*`).
 *
 * The bulk modal only talks to the queue through this file, so the route root,
 * the nonce header and the error shape live in one place.
 */

/**
 * An error of a queue call. `code` is the REST error code of the server (for
 * example `provider_not_configured`), `status` the HTTP status (0 when the
 * server could not be reached).
 */
export class QueueError extends Error {
    constructor(message, code = '', status = 0) {
        super(message);
        this.name = 'QueueError';
        this.code = code;
        this.status = status;
    }
}

/**
 * Whether this page was given the queue route root.
 *
 * @return {boolean}
 */
export const queueAvailable = () => Boolean(window.atfp_bulk_translate_object?.queueRouteUrl);

const buildUrl = (path, query) => {
    const root = String(window.atfp_bulk_translate_object?.queueRouteUrl || '').replace(/\/+$/, '');
    const url = new URL(`${root}/${path}`, window.location.href);

    Object.keys(query).forEach((key) => {
        const value = query[key];

        if (undefined === value || null === value || '' === value) {
            return;
        }

        url.searchParams.set(key, Array.isArray(value) ? value.join(',') : String(value));
    });

    return url.toString();
};

/**
 * Calls one queue route.
 *
 * @param {string} path             Route below `queue/`, for example `status`.
 * @param {Object} options          Options.
 * @param {string} options.method   GET (default) or POST.
 * @param {Object} options.query    Query string values (GET).
 * @param {Object} options.body     JSON body (POST).
 * @return {Promise<Object>} The decoded answer of the server.
 * @throws {QueueError}
 */
export const queueRequest = async (path, { method = 'GET', query = {}, body } = {}) => {
    const headers = {
        Accept: 'application/json',
        'X-WP-Nonce': window.atfp_bulk_translate_object?.nonce || '',
    };

    const options = { method, headers, credentials: 'same-origin' };

    if (undefined !== body) {
        headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(body);
    }

    let response;

    try {
        response = await fetch(buildUrl(path, query), options);
    } catch (error) {
        throw new QueueError(__('The server could not be reached. Please check your connection and try again.', 'automatic-translations-for-polylang'), 'network', 0);
    }

    let data = null;

    try {
        data = await response.json();
    } catch (error) {
        data = null;
    }

    if (!response.ok) {
        const message = data && 'string' === typeof data.message && data.message
            ? data.message
            : __('The translation request failed. Please try again.', 'automatic-translations-for-polylang');

        throw new QueueError(message, data && data.code ? String(data.code) : '', response.status);
    }

    return data || {};
};
