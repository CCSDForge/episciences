/**
 * Turnitin similarity check panel of the paper management page (spec §6.3, §6.4).
 *
 * The server renders the panel body (partials/paper_similarity_body.phtml); this script sends the buttons to
 * similaritycheck/*, puts the body it gets back in place, and asks for the status again while Turnitin works.
 * The viewer URL is opened at once and never kept: it is a short-lived URL with a bearer token (spec §4.5.2).
 */
(function () {
    'use strict';

    /** Delay between two status requests while Turnitin works. */
    const POLL_DELAY_MS = 30000;

    let pollTimer = null;
    /** Status request in flight, aborted when a button is used: its answer would be older. */
    let pollRequest = null;

    /** JS_PREFIX_URL is read here and not when the script loads: the layout declares it after this file. */
    function endpoint(action) {
        return JS_PREFIX_URL + 'similaritycheck/' + action;
    }

    function csrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    function safeHtml(html) {
        if (typeof sanitizeHTML === 'function') {
            return sanitizeHTML(html);
        }
        const div = document.createElement('div');
        div.textContent = html;
        return div.innerHTML;
    }

    /**
     * @param {string} action similaritycheck action
     * @param {string} docid
     * @param {boolean} change POST with the CSRF token, else GET
     * @param {AbortSignal} [signal]
     * @returns {Promise<{ok: boolean, status: number, aborted: boolean, data: object|null}>}
     */
    async function send(action, docid, change, signal) {
        const headers = { 'X-Requested-With': 'XMLHttpRequest' };
        const options = {
            method: change ? 'POST' : 'GET',
            headers,
            credentials: 'same-origin',
            signal,
        };
        let url = endpoint(action);

        if (change) {
            headers['Content-Type'] = 'application/x-www-form-urlencoded';
            headers['X-CSRF-Token'] = csrfToken();
            options.body = new URLSearchParams({ docid }).toString();
        } else {
            url += '?' + new URLSearchParams({ docid }).toString();
        }

        try {
            const response = await fetch(url, options);
            let data = null;
            try {
                data = await response.json();
            } catch (e) {
                data = null;
            }
            return {
                ok: response.ok,
                status: response.status,
                aborted: false,
                data,
            };
        } catch (e) {
            return {
                ok: false,
                status: 0,
                aborted: e && e.name === 'AbortError',
                data: null,
            };
        }
    }

    /** Says a message in the live region; emptied first, so that the same message is said again. */
    function say(panel, message) {
        const region = panel.querySelector('.similarity-check-message');
        if (!region) {
            return;
        }
        region.textContent = '';
        if (message) {
            requestAnimationFrame(() => {
                region.textContent = message;
            });
        }
    }

    function isWaiting(panel) {
        const state = panel.querySelector('.similarity-check-state');
        return Boolean(state && state.dataset.waiting === '1');
    }

    function setBusy(panel, busy) {
        const body = panel.querySelector('.similarity-check-body');
        if (body) {
            body.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
        panel.querySelectorAll('[data-similarity-action]').forEach(button => {
            button.disabled = busy;
        });
    }

    function stopPolling() {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
        if (pollRequest !== null) {
            pollRequest.abort();
            pollRequest = null;
        }
    }

    /** Asks for the status again later, while Turnitin works and the page is visible. */
    function schedulePoll(panel) {
        stopPolling();
        if (isWaiting(panel) && !document.hidden) {
            pollTimer = setTimeout(() => refreshStatus(panel), POLL_DELAY_MS);
        }
    }

    /**
     * Puts a new panel body in place, unless unchanged. The keyboard focus stays on the same button, or goes to the
     * body when that button is gone, instead of falling back to the top of the page. Returns whether it changed.
     */
    function replaceBody(panel, html) {
        const body = panel.querySelector('.similarity-check-body');
        const clean = safeHtml(html);
        if (!body || body.innerHTML === clean) {
            return false;
        }

        const focused = body.contains(document.activeElement)
            ? document.activeElement.dataset.similarityAction
            : null;
        body.innerHTML = clean;

        if (focused) {
            const button = body.querySelector(
                `[data-similarity-action="${focused}"]`
            );
            (button || body).focus();
        }
        return true;
    }

    /** The action of the panel button that has the keyboard focus, if any. */
    function focusedAction(panel) {
        const active = document.activeElement;
        return active && panel.contains(active)
            ? active.dataset.similarityAction || null
            : null;
    }

    /**
     * Gives the focus back after a button: browsers drop the focus of a disabled button (setBusy), so it falls back
     * to the top of the page. It goes to the same button, or to the panel body when that button is gone. A focus
     * the user moved elsewhere meanwhile is left alone.
     */
    function keepFocus(panel, action) {
        const active = document.activeElement;
        if (!action || (active && active !== document.body)) {
            return;
        }
        const body = panel.querySelector('.similarity-check-body');
        const button = body
            ? body.querySelector(`[data-similarity-action="${action}"]`)
            : null;
        const target = button || body;
        if (target) {
            target.focus();
        }
    }

    /**
     * Puts an answer in place: the panel body, then the message. A new state without a message clears the previous
     * one ("The check has started" under a score).
     */
    function show(panel, result) {
        const data = result.data || {};
        const changed =
            typeof data.panel === 'string' && replaceBody(panel, data.panel);

        if (!result.ok) {
            say(panel, data.message || panel.dataset.networkError);
        } else if (typeof data.message === 'string') {
            say(panel, data.message);
        } else if (changed) {
            say(panel, '');
        }

        // A refused request (rights removed, logged out) is not asked again
        if (result.status < 400 || result.status >= 500) {
            schedulePoll(panel);
        }
    }

    async function refreshStatus(panel) {
        pollTimer = null;
        pollRequest = new AbortController();
        const result = await send(
            'status',
            panel.dataset.docid,
            false,
            pollRequest.signal
        );
        pollRequest = null;

        if (result.aborted) {
            return;
        }
        if (result.ok) {
            show(panel, result);
        } else if (result.status >= 400 && result.status < 500) {
            say(
                panel,
                (result.data && result.data.message) ||
                    panel.dataset.networkError
            );
        } else {
            schedulePoll(panel);
        }
    }

    /**
     * Opens the interactive report. The tab is opened during the click (a later one would be blocked as a pop-up),
     * then sent to the viewer URL, which is not kept.
     */
    async function openViewer(panel) {
        const tab = window.open('', '_blank');
        const result = await send('viewer', panel.dataset.docid, true);
        const url =
            result.ok && result.data && result.data.done
                ? result.data.url
                : null;
        const valid = typeof url === 'string' && /^https:\/\//.test(url);

        if (valid && tab) {
            tab.opener = null;
            tab.location.href = url;
            say(panel, '');
            return;
        }

        if (tab) {
            tab.close();
        }
        if (valid) {
            say(panel, panel.dataset.popupBlocked);
            return;
        }
        say(
            panel,
            (result.data && result.data.message) || panel.dataset.networkError
        );
    }

    async function act(panel, action) {
        if (action === 'start' && !window.confirm(panel.dataset.confirmStart)) {
            return;
        }

        const focused = focusedAction(panel);
        stopPolling();
        setBusy(panel, true);
        try {
            if (action === 'viewer') {
                await openViewer(panel);
                schedulePoll(panel);
            } else {
                show(panel, await send(action, panel.dataset.docid, true));
            }
        } finally {
            setBusy(panel, false);
            keepFocus(panel, focused);
        }
    }

    function init() {
        const panel = document.getElementById('similarity-check');
        if (!panel) {
            return;
        }

        panel.addEventListener('click', event => {
            const button = event.target.closest('[data-similarity-action]');
            if (button && panel.contains(button) && !button.disabled) {
                event.preventDefault();
                act(panel, button.dataset.similarityAction);
            }
        });

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                stopPolling();
            } else if (isWaiting(panel)) {
                refreshStatus(panel);
            }
        });

        schedulePoll(panel);
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', init);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { init, stopPolling, POLL_DELAY_MS };
    }
})();
