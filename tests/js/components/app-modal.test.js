/**
 * Shared modal (public/js/components/app-modal.js)
 */
const { axe } = require('../helpers/axe');

/** jsdom has no modal dialog: the open state, the close and cancel events are enough here */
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

function htmlResponse(body, status = 200) {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        statusText: '',
        text: () => Promise.resolve(body),
    });
}

async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

const modal = () => document.getElementById('modal-box');
const body = () => modal().querySelector('.modal-body');
const submitButton = () => document.getElementById('submit-modal');

let api;

beforeAll(() => {
    polyfillDialog();
    window.apiFetch = require('../../../public/js/common/http').apiFetch;
    api = require('../../../public/js/components/app-modal.js');
    api.init();
});

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="modal-token">';
    document.body.innerHTML = '';
    global.fetch = jest.fn(() => htmlResponse('<p>Content</p>'));
    window.loadScripts = jest.fn(() => Promise.resolve([]));
    jest.useRealTimers();
});

describe('opening a URL', () => {
    test('posts the query parameters with ajax=true, with the XHR and CSRF headers', async () => {
        api.openModal(
            '/administratepaper/updatedeadline/aid/9?docid=12',
            'Deadline'
        );
        await flush();

        const [path, init] = global.fetch.mock.calls[0];
        expect(path).toBe('/administratepaper/updatedeadline/aid/9');
        expect(init.method).toBe('POST');
        expect(init.body.toString()).toBe('docid=12&ajax=true');
        expect(init.headers.get('X-Requested-With')).toBe('XMLHttpRequest');
        expect(init.headers.get('X-CSRF-Token')).toBe('modal-token');
    });

    test('shows the content in a dialog named by its title', async () => {
        const loaded = jest.fn();
        api.getModal().addEventListener('modal:loaded', loaded);

        api.openModal('/grid/view?rgid=3', 'Grid <preview>');
        await flush();

        expect(modal().open).toBe(true);
        expect(modal().tagName).toBe('DIALOG');
        expect(
            document.getElementById(modal().getAttribute('aria-labelledby'))
                .textContent
        ).toBe('Grid <preview>');
        expect(body().textContent).toBe('Content');
        expect(loaded).toHaveBeenCalledTimes(1);
        expect(await axe(document.body)).toHaveNoViolations();
    });

    test('does not run the scripts nor the inline handlers of the content', async () => {
        global.fetch = jest.fn(() =>
            htmlResponse(
                '<form><button type="button" onclick="window.pwned = 1">x</button></form>' +
                    '<script>window.pwned = 2;</script><img src="x" onerror="window.pwned = 3">'
            )
        );

        api.openModal('/paper/answerrequest?id=1', 'Answer');
        await flush();

        expect(body().querySelector('script')).toBeNull();
        expect(body().querySelector('[onclick], [onerror]')).toBeNull();
        expect(window.pwned).toBeUndefined();
    });

    test('refuses a URL of another origin', () => {
        jest.spyOn(console, 'warn').mockImplementation(() => {});

        expect(api.openModal('https://evil.example/x', 'x')).toBe(false);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('a content that cannot be loaded shows an alert and a retry button, without submit', async () => {
        global.fetch = jest.fn(() => htmlResponse('', 404));

        api.openModal('/administratepaper/log?id=1', 'Log');
        await flush();

        expect(body().querySelector('[role="alert"]').textContent).toBe(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
        );
        expect(submitButton().hidden).toBe(true);

        global.fetch = jest.fn(() => htmlResponse('<p>Again</p>'));
        body().querySelector('button').click();
        await flush();

        expect(body().textContent).toBe('Again');
    });

    test('the width is a CSS length only, the submit button can be hidden', () => {
        api.openModal(undefined, 'x', { width: '50%', hidesubmit: 'true' });

        expect(modal().style.width).toMatch(/^min\(50%/);
        expect(submitButton().hidden).toBe(true);

        api.openModal(undefined, 'x', { width: '50%;background:red' });

        expect(modal().style.width).toBe('');
        expect(submitButton().hidden).toBe(false);
    });
});

describe('a.modal-opener', () => {
    test('opens its URL with its data attributes as parameters', async () => {
        document.body.innerHTML =
            '<a class="modal-opener" href="/administratepaper/log?id=4" title="Log" data-width="50%" data-hidesubmit="true">Log</a>';

        document.querySelector('a').click();
        await flush();

        expect(global.fetch.mock.calls[0][0]).toBe('/administratepaper/log');
        expect(modal().querySelector('.modal-title').textContent).toBe('Log');
        expect(submitButton().hidden).toBe(true);
    });
});

describe('data-js-init', () => {
    test('runs a page initializer with its data, once per element', async () => {
        const init = jest.fn();
        api.registerJsInitializer('test-init', init);
        global.fetch = jest.fn(() =>
            htmlResponse(
                '<div data-js-init="test-init" data-js-init-data="{&quot;id&quot;:7}">x</div>'
            )
        );

        api.openModal('/x', 'x');
        await flush();
        await api.initJsComponents(document);

        expect(init).toHaveBeenCalledTimes(1);
        expect(init.mock.calls[0][0]).toBe(
            body().querySelector('[data-js-init]')
        );
        expect(init.mock.calls[0][1]).toEqual({ id: 7 });
    });

    test('a known name loads its scripts and copies only its own globals', async () => {
        global.fetch = jest.fn(() =>
            htmlResponse(
                '<div data-js-init="update-deadline" data-js-init-data="' +
                    '{&quot;reviewer&quot;:{&quot;uid&quot;:1},&quot;translate&quot;:&quot;x&quot;}">x</div>'
            )
        );

        api.openModal('/administratepaper/updatedeadline/aid/1', 'x');
        await flush();

        expect(window.loadScripts).toHaveBeenCalledWith(
            ['/js/administratepaper/updatedeadline-modal.js'],
            { reload: true }
        );
        expect(window.reviewer).toEqual({ uid: 1 });
        expect(window.paper).toBeNull();
        expect(typeof window.translate).toBe('function');
    });

    test('an unknown name runs nothing', async () => {
        const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
        document.body.innerHTML = '<div data-js-init="anything">x</div>';

        await api.initJsComponents(document);

        expect(window.loadScripts).not.toHaveBeenCalled();
        expect(warn).toHaveBeenCalledWith('Unknown data-js-init:', 'anything');
    });
});

describe('the submit button', () => {
    test('runs the callback of the opener, with the opener', () => {
        const callback = jest.fn();
        api.registerModalCallback('test-submit', callback);
        const opener = document.createElement('a');

        api.openModal(
            undefined,
            'x',
            { callback: 'test-submit' },
            { target: opener }
        );
        submitButton().click();

        expect(callback).toHaveBeenCalledWith(opener);
    });

    test('runs the handler of the content, reset at the next opening', () => {
        const handler = jest.fn();
        api.openModal(undefined, 'x');
        api.setModalSubmitHandler(handler);

        submitButton().click();
        expect(handler).toHaveBeenCalledTimes(1);

        api.openModal(undefined, 'y');
        submitButton().click();
        expect(handler).toHaveBeenCalledTimes(1);
    });

    test('submits a valid form of the content and closes the modal', () => {
        api.openModal(undefined, 'x');
        body().innerHTML = '<form><input name="a" value="1"></form>';
        const form = body().querySelector('form');
        form.requestSubmit = jest.fn();

        submitButton().click();

        expect(form.requestSubmit).toHaveBeenCalled();
        expect(modal().open).toBe(false);
    });

    test('keeps the modal open on an invalid form', () => {
        api.openModal(undefined, 'x');
        body().innerHTML = '<form><input name="a" required></form>';
        const form = body().querySelector('form');
        form.requestSubmit = jest.fn();
        form.reportValidity = jest.fn();

        submitButton().click();

        expect(form.requestSubmit).not.toHaveBeenCalled();
        expect(form.reportValidity).toHaveBeenCalled();
        expect(modal().open).toBe(true);
    });
});

describe('closing', () => {
    test('the close buttons and Escape close the modal, then run the onclose callback', () => {
        const onclose = jest.fn();
        api.registerModalCallback('test-close', onclose);

        api.openModal(undefined, 'x', { onclose: 'test-close' });
        modal().querySelector('.modal-footer [data-modal-close]').click();
        expect(modal().open).toBe(false);
        expect(onclose).toHaveBeenCalledTimes(1);

        api.openModal(undefined, 'x');
        modal().dispatchEvent(new Event('cancel', { cancelable: true }));
        expect(modal().open).toBe(false);
        expect(onclose).toHaveBeenCalledTimes(1);
    });

    test('the content can keep the modal open', () => {
        api.openModal(undefined, 'x');
        const keepOpen = event => event.preventDefault();
        modal().addEventListener('modal:beforeclose', keepOpen);

        expect(api.closeModal()).toBe(false);
        expect(modal().open).toBe(true);

        modal().removeEventListener('modal:beforeclose', keepOpen);
        expect(api.closeModal()).toBe(true);
        expect(modal().open).toBe(false);
    });
});

describe('a frame printed by the view (partials/modal.phtml)', () => {
    test('is reused with its content', () => {
        document.body.innerHTML =
            '<dialog id="modal-box" class="app-dialog app-modal" aria-labelledby="modal-title">' +
            '<div class="modal-content"><h2 class="modal-title" id="modal-title"></h2>' +
            '<p class="sr-only app-modal-status" role="status"></p>' +
            '<div class="modal-body"><form id="metadata"></form></div>' +
            '<div class="modal-footer"><button type="button" id="submit-modal">OK</button></div>' +
            '</div></dialog>';

        api.openModal(undefined, 'Metadata');

        expect(document.querySelectorAll('#modal-box')).toHaveLength(1);
        expect(modal().open).toBe(true);
        expect(document.getElementById('metadata')).not.toBeNull();
        expect(modal().querySelector('.modal-title').textContent).toBe(
            'Metadata'
        );
    });
});

describe('TinyMCE in the modal', () => {
    test('the container of the editor dialogs is moved into the open modal', async () => {
        api.openModal(undefined, 'x');
        const sink = document.createElement('div');
        sink.className = 'tox-silver-sink tox-tinymce-aux';

        document.body.appendChild(sink);
        await flush();

        expect(sink.parentElement).toBe(modal());
    });
});
