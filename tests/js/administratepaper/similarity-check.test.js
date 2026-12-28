/**
 * Test suite for public/js/administratepaper/similarity-check.js
 *
 * Covers: the buttons sent to the server (CSRF, docid), the panel body put back in place, the messages of the live
 * region, the confirmation of the billable check, the viewer tab, and the status asked again while Turnitin works.
 */

'use strict';

global.sanitizeHTML = jest.fn(html => html);
global.JS_PREFIX_URL = '/dev/';

const {
    init,
    POLL_DELAY_MS,
    stopPolling,
} = require('../../../public/js/administratepaper/similarity-check');

function body(waiting, actions) {
    const buttons = actions
        .map(
            action =>
                `<button type="button" data-similarity-action="${action}">${action}</button>`
        )
        .join('');
    return `<div class="similarity-check-state" data-waiting="${waiting ? '1' : '0'}">${buttons}</div>`;
}

function setUpPage(waiting = false, actions = ['start']) {
    document.head.innerHTML = '<meta name="csrf-token" content="token-123">';
    document.body.innerHTML = `
        <div id="similarity-check" data-docid="4242" data-network-error="Network error" data-popup-blocked="Pop-up blocked" data-confirm-start="Billed: start?">
            <div class="similarity-check-body" tabindex="-1">${body(waiting, actions)}</div>
            <p class="similarity-check-message" role="status" aria-live="polite"></p>
        </div>`;
    init();
    return document.getElementById('similarity-check');
}

function answer(status, data) {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        json: () => Promise.resolve(data),
    });
}

function click(action) {
    document.querySelector(`[data-similarity-action="${action}"]`).click();
}

async function settle() {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
    // Messages are written on the next animation frame (said again when repeated)
    jest.advanceTimersByTime(20);
}

describe('similarity-check.js', () => {
    beforeEach(() => {
        jest.useFakeTimers();
        global.fetch.mockReset();
        global.sanitizeHTML.mockClear();
        window.confirm = jest.fn(() => true);
        Object.defineProperty(document, 'hidden', {
            configurable: true,
            get: () => false,
        });
    });

    afterEach(() => {
        stopPolling();
        jest.useRealTimers();
    });

    test('does nothing without the panel', () => {
        document.body.innerHTML = '';
        expect(() => init()).not.toThrow();
    });

    test('asks for confirmation before the billable check, and sends nothing when refused', async () => {
        setUpPage();
        window.confirm = jest.fn(() => false);

        click('start');
        await settle();

        expect(window.confirm).toHaveBeenCalledWith('Billed: start?');
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('posts the button with the CSRF token, then shows the new panel and the message', async () => {
        const panel = setUpPage();
        global.fetch.mockReturnValueOnce(
            answer(200, {
                done: true,
                waiting: true,
                message: 'Started',
                panel: body(true, ['refresh']),
            })
        );

        click('start');
        await settle();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/dev/similaritycheck/start');
        expect(options.method).toBe('POST');
        expect(options.headers['X-CSRF-Token']).toBe('token-123');
        expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(options.body).toBe('docid=4242');
        expect(global.sanitizeHTML).toHaveBeenCalled();
        expect(
            panel.querySelector('[data-similarity-action="refresh"]')
        ).not.toBeNull();
        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Started');
        expect(
            panel
                .querySelector('.similarity-check-body')
                .getAttribute('aria-busy')
        ).toBe('false');
    });

    test('says the network error when the request fails', async () => {
        const panel = setUpPage();
        global.fetch.mockReturnValueOnce(Promise.reject(new Error('offline')));

        click('start');
        await settle();

        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Network error');
    });

    test('says the message of a refused request', async () => {
        const panel = setUpPage();
        global.fetch.mockReturnValueOnce(
            answer(403, { done: false, message: 'Session expired' })
        );

        click('start');
        await settle();

        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Session expired');
    });

    test('asks for the status again while Turnitin works, and stops once done', async () => {
        setUpPage(true, []);
        global.fetch
            .mockReturnValueOnce(
                answer(200, { waiting: true, panel: body(true, []) })
            )
            .mockReturnValueOnce(
                answer(200, { waiting: false, panel: body(false, ['viewer']) })
            );

        jest.advanceTimersByTime(POLL_DELAY_MS);
        await settle();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][0]).toBe(
            '/dev/similaritycheck/status?docid=4242'
        );
        expect(global.fetch.mock.calls[0][1].method).toBe('GET');

        jest.advanceTimersByTime(POLL_DELAY_MS);
        await settle();
        expect(global.fetch).toHaveBeenCalledTimes(2);

        jest.advanceTimersByTime(POLL_DELAY_MS * 3);
        await settle();
        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    test('clears the message of the button once the polled state changes, and keeps it while it does not', async () => {
        const panel = setUpPage(false, ['start']);
        const message = panel.querySelector('.similarity-check-message');
        global.fetch
            .mockReturnValueOnce(
                answer(200, {
                    done: true,
                    message: 'The check has started.',
                    panel: body(true, []),
                })
            )
            .mockReturnValueOnce(answer(200, { panel: body(true, []) }))
            .mockReturnValueOnce(
                answer(200, { panel: body(false, ['viewer']) })
            );

        click('start');
        await settle();
        expect(message.textContent).toBe('The check has started.');

        jest.advanceTimersByTime(POLL_DELAY_MS);
        await settle();
        expect(message.textContent).toBe('The check has started.');

        jest.advanceTimersByTime(POLL_DELAY_MS);
        await settle();
        expect(message.textContent).toBe('');
    });

    test('does not ask for the status while the page is hidden', async () => {
        Object.defineProperty(document, 'hidden', {
            configurable: true,
            get: () => true,
        });
        setUpPage(true, []);

        jest.advanceTimersByTime(POLL_DELAY_MS * 2);
        await settle();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('opens the tab during the click, then sends it to the viewer URL without keeping it', async () => {
        const panel = setUpPage(false, ['viewer']);
        const tab = {
            opener: 'page',
            location: { href: '' },
            close: jest.fn(),
        };
        window.open = jest.fn(() => tab);
        global.fetch.mockReturnValueOnce(
            answer(200, {
                done: true,
                url: 'https://viewer.example/launch?token=t',
            })
        );

        click('viewer');
        expect(window.open).toHaveBeenCalledWith('', '_blank');
        await settle();

        expect(tab.opener).toBeNull();
        expect(tab.location.href).toBe('https://viewer.example/launch?token=t');
        expect(panel.innerHTML).not.toContain('token=t');
    });

    test('closes the tab and says why when the viewer is not available', async () => {
        const panel = setUpPage(false, ['viewer']);
        const tab = {
            opener: 'page',
            location: { href: '' },
            close: jest.fn(),
        };
        window.open = jest.fn(() => tab);
        global.fetch.mockReturnValueOnce(
            answer(200, { done: false, message: 'Turnitin unreachable' })
        );

        click('viewer');
        await settle();

        expect(tab.close).toHaveBeenCalled();
        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Turnitin unreachable');
    });

    test('never opens a URL that is not HTTPS', async () => {
        setUpPage(false, ['viewer']);
        const tab = {
            opener: 'page',
            location: { href: '' },
            close: jest.fn(),
        };
        window.open = jest.fn(() => tab);
        global.fetch.mockReturnValueOnce(
            answer(200, { done: true, url: 'javascript:alert(1)' })
        );

        click('viewer');
        await settle();

        expect(tab.location.href).toBe('');
        expect(tab.close).toHaveBeenCalled();
    });

    test('keeps the keyboard focus on the button used when the panel body is replaced', async () => {
        const panel = setUpPage(true, ['refresh']);
        global.fetch.mockReturnValueOnce(
            answer(200, {
                done: true,
                panel: body(true, ['refresh', 'viewer']),
            })
        );
        const button = panel.querySelector(
            '[data-similarity-action="refresh"]'
        );
        button.focus();

        button.click();
        await settle();

        expect(document.activeElement).toBe(
            panel.querySelector('[data-similarity-action="refresh"]')
        );
    });

    test('moves the focus to the panel body when the button used is gone', async () => {
        const panel = setUpPage(false, ['start']);
        global.fetch.mockReturnValueOnce(
            answer(200, { done: true, panel: body(true, []) })
        );
        const button = panel.querySelector('[data-similarity-action="start"]');
        button.focus();

        button.click();
        await settle();

        expect(document.activeElement).toBe(
            panel.querySelector('.similarity-check-body')
        );
    });

    // Browsers drop the focus of a disabled button while the request runs. jsdom keeps it, and ignores blur() on a
    // disabled element: the button is enabled for a moment to drop its focus as a browser would.
    function answerAfterBlur(status, data) {
        return () => {
            const button = document.activeElement;
            button.disabled = false;
            button.blur();
            button.disabled = true;
            return answer(status, data);
        };
    }

    test('gives the focus back to the panel body when the button used was disabled then removed', async () => {
        const panel = setUpPage(false, ['start']);
        global.fetch.mockImplementationOnce(
            answerAfterBlur(200, { done: true, panel: body(true, []) })
        );
        const button = panel.querySelector('[data-similarity-action="start"]');
        button.focus();

        button.click();
        await settle();

        expect(document.activeElement).toBe(
            panel.querySelector('.similarity-check-body')
        );
    });

    test('gives the focus back to the button used when it was disabled and is still there', async () => {
        const panel = setUpPage(true, ['refresh']);
        global.fetch.mockImplementationOnce(
            answerAfterBlur(200, {
                done: true,
                panel: body(true, ['refresh']),
            })
        );
        const button = panel.querySelector(
            '[data-similarity-action="refresh"]'
        );
        button.focus();

        button.click();
        await settle();

        expect(document.activeElement).toBe(
            panel.querySelector('[data-similarity-action="refresh"]')
        );
    });

    test('leaves the focus the user moved elsewhere during the request', async () => {
        const panel = setUpPage(false, ['start']);
        const elsewhere = document.createElement('input');
        document.body.appendChild(elsewhere);
        global.fetch.mockImplementationOnce(() => {
            elsewhere.focus();
            return answer(200, { done: true, panel: body(true, []) });
        });
        const button = panel.querySelector('[data-similarity-action="start"]');
        button.focus();

        button.click();
        await settle();

        expect(document.activeElement).toBe(elsewhere);
    });

    test('stops asking for the status once it is refused', async () => {
        const panel = setUpPage(true, []);
        global.fetch.mockReturnValueOnce(
            answer(403, { done: false, message: 'Not allowed' })
        );

        jest.advanceTimersByTime(POLL_DELAY_MS);
        await settle();
        jest.advanceTimersByTime(POLL_DELAY_MS * 3);
        await settle();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Not allowed');
    });

    test('says the pop-up was blocked when the tab could not be opened', async () => {
        const panel = setUpPage(false, ['viewer']);
        window.open = jest.fn(() => null);
        global.fetch.mockReturnValueOnce(
            answer(200, {
                done: true,
                url: 'https://viewer.example/launch?token=t',
            })
        );

        click('viewer');
        await settle();

        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Pop-up blocked');
    });

    test('a button cancels the status request in flight, whose older answer is dropped', async () => {
        const panel = setUpPage(true, ['refresh']);
        let pollSignal = null;
        global.fetch
            .mockImplementationOnce((url, options) => {
                pollSignal = options.signal;
                return new Promise(() => {});
            })
            .mockReturnValueOnce(
                answer(200, { done: true, panel: body(false, ['viewer']) })
            );

        jest.advanceTimersByTime(POLL_DELAY_MS);
        click('refresh');
        await settle();

        expect(pollSignal.aborted).toBe(true);
        expect(
            panel.querySelector('[data-similarity-action="viewer"]')
        ).not.toBeNull();
    });

    test('keeps asking for the status after a server error or a lost connection', async () => {
        setUpPage(true, []);
        global.fetch
            .mockReturnValueOnce(answer(503, null))
            .mockImplementationOnce(() =>
                Promise.reject(new TypeError('offline'))
            )
            .mockReturnValueOnce(
                answer(200, { waiting: false, panel: body(false, ['viewer']) })
            );

        for (let i = 0; i < 3; i++) {
            jest.advanceTimersByTime(POLL_DELAY_MS);
            await settle();
        }

        expect(global.fetch).toHaveBeenCalledTimes(3);
        expect(
            document.querySelector('[data-similarity-action="viewer"]')
        ).not.toBeNull();
    });

    test('stops asking for the status while the page is hidden, and asks at once when it is shown again', async () => {
        let hidden = false;
        Object.defineProperty(document, 'hidden', {
            configurable: true,
            get: () => hidden,
        });
        setUpPage(true, []);
        // Every test runs init(): the listeners of earlier tests ask too, so every answer is the same
        global.fetch.mockImplementation(() =>
            answer(200, { waiting: false, panel: body(false, ['viewer']) })
        );

        hidden = true;
        document.dispatchEvent(new Event('visibilitychange'));
        jest.advanceTimersByTime(POLL_DELAY_MS * 2);
        await settle();
        expect(global.fetch).not.toHaveBeenCalled();

        hidden = false;
        document.dispatchEvent(new Event('visibilitychange'));
        await settle();
        expect(global.fetch).toHaveBeenCalled();
        expect(
            document.querySelector('[data-similarity-action="viewer"]')
        ).not.toBeNull();
    });

    test('says the network error when a refused answer is not JSON', async () => {
        const panel = setUpPage(false, ['start']);
        global.fetch.mockReturnValueOnce(
            Promise.resolve({
                ok: false,
                status: 400,
                json: () => Promise.reject(new SyntaxError('not JSON')),
            })
        );

        click('start');
        await settle();

        expect(
            panel.querySelector('.similarity-check-message').textContent
        ).toBe('Network error');
    });

    test('shows the panel as text when the sanitizer is not loaded', async () => {
        const sanitizer = global.sanitizeHTML;
        delete global.sanitizeHTML;
        try {
            const panel = setUpPage(false, ['start']);
            global.fetch.mockReturnValueOnce(
                answer(200, {
                    done: true,
                    panel: '<img src="x" onerror="alert(1)">',
                })
            );

            click('start');
            await settle();

            const panelBody = panel.querySelector('.similarity-check-body');
            expect(panelBody.querySelector('img')).toBeNull();
            expect(panelBody.textContent).toBe(
                '<img src="x" onerror="alert(1)">'
            );
        } finally {
            global.sanitizeHTML = sanitizer;
        }
    });
});
