/**
 * Profile dialog (public/js/user/profile-dialog.js)
 */
const profileDialog = require('../../../public/js/user/profile-dialog.js');

const UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';
const CARD_URL = '/user/card/uuid/' + UUID;
const PAGE_URL = '/user/view/uuid/' + UUID;
const CARD_HTML =
    '<div class="profile-card"><h2 data-profile-card-title>Ada &lt;Editor&gt;</h2>' +
    '<p class="affiliation">Inria</p><script>window.pwned = true;</script></div>';

/** jsdom has no modal dialog: the open state is enough for these tests */
function polyfillDialog() {
    const proto = window.HTMLDialogElement.prototype;
    proto.showModal = function () {
        this.setAttribute('open', '');
    };
    proto.close = function () {
        if (this.hasAttribute('open')) {
            this.removeAttribute('open');
            this.dispatchEvent(new Event('close'));
        }
    };
}

function response(status, body, type = 'text/html; charset=UTF-8') {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        headers: {
            get: name => (name.toLowerCase() === 'content-type' ? type : null),
        },
        text: () => Promise.resolve(body),
    });
}

function renderLink(card = CARD_URL) {
    document.body.innerHTML =
        '<a id="link" href="' +
        PAGE_URL +
        '" data-profile-dialog data-profile-card="' +
        card +
        '" aria-haspopup="dialog">Ada</a><button id="other">Other</button>';
    return document.getElementById('link');
}

function click(element, options = {}) {
    const event = new MouseEvent('click', {
        bubbles: true,
        cancelable: true,
        button: 0,
        ...options,
    });
    element.dispatchEvent(event);
    return event;
}

const flush = () => new Promise(resolve => setTimeout(resolve, 0));
const dialog = () => document.getElementById('profile-dialog');

beforeAll(() => {
    polyfillDialog();
    profileDialog.init();
});

beforeEach(() => {
    global.fetch = jest.fn(() => response(200, CARD_HTML));
    // the dialog is created once and reused, like on a page
    if (dialog()) {
        dialog().close();
    }
});

describe('opening', () => {
    test('a plain click opens the dialog with the card instead of following the link', async () => {
        const link = renderLink();

        const event = click(link);
        await flush();

        expect(event.defaultPrevented).toBe(true);
        expect(global.fetch).toHaveBeenCalledWith(
            CARD_URL,
            expect.objectContaining({ credentials: 'same-origin' })
        );
        expect(dialog().hasAttribute('open')).toBe(true);
        expect(dialog().getAttribute('aria-labelledby')).toBe(
            'profile-dialog-title'
        );
        expect(
            document.getElementById('profile-dialog-title').textContent
        ).toBe('Ada <Editor>');
        expect(dialog().querySelector('.affiliation').textContent).toBe(
            'Inria'
        );
        // the heading of the card names the dialog: it is not repeated in the body
        expect(
            dialog().querySelector(
                '.profile-dialog-body [data-profile-card-title]'
            )
        ).toBeNull();
        expect(
            dialog()
                .querySelector('.profile-dialog-body')
                .hasAttribute('aria-busy')
        ).toBe(false);
        expect(dialog().querySelector('.modal-footer')).toBeNull();
    });

    test('scripts of the fragment are dropped', async () => {
        click(renderLink());
        await flush();

        expect(dialog().querySelector('script')).toBeNull();
        expect(window.pwned).toBeUndefined();
    });

    test('the loading state is announced outside the busy region, once the dialog is shown', async () => {
        global.fetch = jest.fn(() => new Promise(() => {}));
        click(renderLink());

        const body = dialog().querySelector('.profile-dialog-body');
        const status = dialog().querySelector('[role="status"]');
        expect(body.getAttribute('aria-live')).toBe('polite');
        expect(body.getAttribute('aria-busy')).toBe('true');
        expect(body.textContent).toBe('Chargement…');
        expect(body.querySelector('p').getAttribute('aria-hidden')).toBe(
            'true'
        );
        expect(body.contains(status)).toBe(false);
        // set in a later task: a live region does not announce a change made while it is hidden
        expect(status.textContent).toBe('');

        await flush();

        expect(status.textContent).toBe('Chargement…');
    });

    test('the loading announcement is cleared when the card is shown', async () => {
        click(renderLink());
        await flush();
        await flush();

        expect(dialog().querySelector('[role="status"]').textContent).toBe('');
        expect(dialog().querySelector('.affiliation')).not.toBeNull();
    });

    test.each([
        ['ctrl', { ctrlKey: true }],
        ['meta', { metaKey: true }],
        ['shift', { shiftKey: true }],
        ['alt', { altKey: true }],
        ['middle button', { button: 1 }],
    ])('a click with %s follows the link', (name, options) => {
        const event = click(renderLink(), options);

        expect(event.defaultPrevented).toBe(false);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test.each([
        ['another origin', 'https://evil.example/user/card/uuid/' + UUID],
        ['another path', '/file/download/' + UUID],
        ['a query string', CARD_URL + '?x=1'],
        ['no uuid', '/user/card/uuid/1804044'],
        ['javascript', 'javascript:alert(1)'],
    ])('a card URL to %s is never loaded', (name, url) => {
        const event = click(renderLink(url));

        expect(event.defaultPrevented).toBe(false);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('a card under a journal prefix is accepted', () => {
        expect(profileDialog.isCardUrl('/myjournal' + CARD_URL)).toBe(true);
    });
});

describe('errors', () => {
    test.each([
        ['a 404', () => response(404, '')],
        ['a non HTML answer', () => response(200, '{}', 'application/json')],
        ['a network error', () => Promise.reject(new TypeError('offline'))],
    ])('%s shows the same message', async (name, answer) => {
        global.fetch = jest.fn(answer);

        click(renderLink());
        await flush();

        expect(
            document.getElementById('profile-dialog-title').textContent
        ).toBe('Profil indisponible');
        expect(
            dialog().querySelector('.profile-dialog-body .text-danger')
        ).not.toBeNull();
    });
});

describe('closing', () => {
    test('the close button closes the dialog and gives the focus back to the link', async () => {
        const link = renderLink();
        click(link);
        await flush();
        document.getElementById('other').focus();

        dialog().querySelector('[data-profile-dialog-close]').click();

        expect(dialog().hasAttribute('open')).toBe(false);
        expect(document.activeElement).toBe(link);
    });

    test('the close button has an accessible name', () => {
        click(renderLink());

        expect(
            dialog()
                .querySelector('[data-profile-dialog-close]')
                .getAttribute('aria-label')
        ).toBe('Fermer');
    });

    test('closing during the loading aborts the request', () => {
        let signal;
        global.fetch = jest.fn((url, options) => {
            signal = options.signal;
            return new Promise(() => {});
        });
        click(renderLink());

        dialog().close();

        expect(signal.aborted).toBe(true);
    });

    test('a second profile opened during the loading aborts the first request', () => {
        const signals = [];
        global.fetch = jest.fn((url, options) => {
            signals.push(options.signal);
            return new Promise(() => {});
        });
        const link = renderLink();

        click(link);
        profileDialog.open(link);

        expect(signals).toHaveLength(2);
        expect(signals[0].aborted).toBe(true);
        expect(signals[1].aborted).toBe(false);
    });

    test('a close event that runs after the dialog was opened again is ignored', () => {
        const signals = [];
        global.fetch = jest.fn((url, options) => {
            signals.push(options.signal);
            return new Promise(() => {});
        });
        const link = renderLink();
        click(link);

        // a browser clears the open state at once and fires the close event in a later task
        dialog().removeAttribute('open');
        click(link);
        dialog().dispatchEvent(new Event('close'));

        expect(dialog().hasAttribute('open')).toBe(true);
        expect(signals).toHaveLength(2);
        expect(signals[1].aborted).toBe(false);

        // the real closing still aborts the request and gives the focus back to the link
        document.getElementById('other').focus();
        dialog().close();

        expect(signals[1].aborted).toBe(true);
        expect(document.activeElement).toBe(link);
    });
});
