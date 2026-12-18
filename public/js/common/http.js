/**
 * Shared HTTP helpers, loaded on every page by the layout (before public/js/functions.js).
 *
 * - getCsrfToken(): per-session CSRF token of the <meta name="csrf-token"> tag
 *   (see Episciences_Csrf_Helper::getSessionToken()).
 * - apiFetch(url, options): fetch() wrapper for the XHR endpoints of the application.
 */

/**
 * Return the per-session CSRF token from the page meta tag, or empty string.
 * @returns {string}
 */
function getCsrfToken() {
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    return csrfMeta ? csrfMeta.content : '';
}

/**
 * Error thrown by apiFetch() when the server answers with a non-2xx status.
 */
class ApiFetchError extends Error {
    /**
     * @param {Response} response
     */
    constructor(response) {
        super('HTTP ' + response.status + ' ' + response.statusText);
        this.name = 'ApiFetchError';
        this.status = response.status;
        this.response = response;
    }
}

/**
 * @param {string} url
 * @returns {boolean} true if the URL targets the origin of the current page
 */
function isSameOriginUrl(url) {
    try {
        return (
            new URL(url, window.location.href).origin === window.location.origin
        );
    } catch (e) {
        return false;
    }
}

/**
 * Builds the request headers: X-Requested-With (the server answers XHR requests with
 * 403/404, never with a redirect) and, for same-origin requests only, X-CSRF-Token,
 * so that the token never leaks to a third-party host.
 * @param {string} url
 * @param {HeadersInit|undefined} headers
 * @returns {Headers}
 */
function buildApiHeaders(url, headers) {
    const result = new Headers(headers || {});

    if (!result.has('X-Requested-With')) {
        result.set('X-Requested-With', 'XMLHttpRequest');
    }

    const token = getCsrfToken();
    if (token && !result.has('X-CSRF-Token') && isSameOriginUrl(url)) {
        result.set('X-CSRF-Token', token);
    }

    return result;
}

/**
 * Aborts the returned controller when the caller's signal aborts or when the timeout expires.
 * @param {AbortSignal|undefined} signal
 * @param {number} timeout milliseconds, 0 = no timeout
 * @returns {{controller: AbortController, cleanup: function(): void}}
 */
function createApiAbortController(signal, timeout) {
    const controller = new AbortController();
    const abort = () => controller.abort(signal ? signal.reason : undefined);
    let timer = null;

    if (signal) {
        if (signal.aborted) {
            abort();
        } else {
            signal.addEventListener('abort', abort, { once: true });
        }
    }

    if (timeout > 0) {
        timer = setTimeout(
            () => controller.abort(new DOMException('Timeout', 'TimeoutError')),
            timeout
        );
    }

    return {
        controller,
        cleanup: () => {
            if (timer !== null) {
                clearTimeout(timer);
            }
            if (signal) {
                signal.removeEventListener('abort', abort);
            }
        },
    };
}

/**
 * fetch() wrapper for the XHR endpoints of the application:
 * - sends the session cookies (credentials: 'same-origin'),
 * - adds the X-Requested-With and X-CSRF-Token headers (see buildApiHeaders()),
 * - serializes options.json as a JSON body,
 * - aborts on options.signal or after options.timeout milliseconds,
 * - rejects with an ApiFetchError on a non-2xx status.
 *
 * @param {string} url
 * @param {RequestInit & {json?: *, timeout?: number}} [options]
 * @returns {Promise<Response>}
 */
async function apiFetch(url, options = {}) {
    const { json, timeout = 0, signal, headers, ...init } = options;
    const requestHeaders = buildApiHeaders(url, headers);

    if (json !== undefined) {
        requestHeaders.set('Content-Type', 'application/json');
        init.body = JSON.stringify(json);
    }

    const { controller, cleanup } = createApiAbortController(signal, timeout);

    try {
        const response = await fetch(url, {
            credentials: 'same-origin',
            ...init,
            headers: requestHeaders,
            signal: controller.signal,
        });

        if (!response.ok) {
            throw new ApiFetchError(response);
        }

        return response;
    } finally {
        cleanup();
    }
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { ApiFetchError, apiFetch, getCsrfToken };
}
