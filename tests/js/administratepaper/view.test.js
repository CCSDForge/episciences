'use strict';

/**
 * Test suite for pure helper functions exported from
 * public/js/administratepaper/view.js.
 *
 * Covers:
 *  - DOI_PATTERN: regex matches expected valid / invalid DOI strings
 *  - validateDoiInput: empty, pattern-mismatch, and valid cases
 *  - updateDoiDisplay: DOM updates for #doi-link and div.paper-doi a
 *  - removeDoi / getDoiForm: request token header and expired-session
 *    feedback (Bootstrap popover stubbed, form inserted directly)
 */

// ---------------------------------------------------------------------------
// Globals required to load view.js without errors
// ---------------------------------------------------------------------------

// view.js contains a top-level $(document).ready(...) call.
// We provide a minimal jQuery-like stub so that module-load succeeds.
// The stub is intentionally thin — only the methods called at module scope
// need to be implemented; everything else can be a no-op.
const jQueryStub = () => ({
    ready: fn => {
        try {
            fn();
        } catch (_e) {
            /* swallow errors from unrelated code */
        }
    },
    prop: () => jQueryStub(),
    on: () => jQueryStub(),
    off: () => jQueryStub(),
    popover: () => jQueryStub(),
    data: () => null,
    html: () => jQueryStub(),
    text: () => jQueryStub(),
    serialize: () => '',
    find: () => jQueryStub(),
    val: () => '',
    hide: () => jQueryStub(),
    show: () => jQueryStub(),
    fadeIn: () => jQueryStub(),
    fadeOut: () => jQueryStub(),
    append: () => jQueryStub(),
    empty: () => jQueryStub(),
    remove: () => jQueryStub(),
    each: () => jQueryStub(),
    attr: () => null,
    css: () => jQueryStub(),
    closest: () => jQueryStub(),
    is: () => false,
    length: 0,
});
jQueryStub.type = () => 'string';
global.$ = jQueryStub;

// Other globals used by view.js function bodies.
global.sanitizeHTML = undefined;
global.getLoader = () => '';
global.translate = s => s;
global.ajaxRequest = undefined;
global.paper = { repository: 0, title: 'Test', id: { toString: () => '1' } };
global.review = { code: 'test', name: 'Test Review' };
global.locale = 'en';
global.author = '';
global.paper_ratings = '';
global.isRequiredRevisionDeadline = false;
global.htmlEntities = str =>
    String(str).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// Shared "Reload the page" button (loaded before view.js in the page).
global.createDoiReloadButton =
    require('../../../public/js/administratepaper/doi-reload-button').createDoiReloadButton;

// Shared message of a refused DOI request (loaded before view.js in the page).
global.doiRefusalMessage =
    require('../../../public/js/administratepaper/doi-refusal-message').doiRefusalMessage;

// ---------------------------------------------------------------------------
// Load the module under test
// ---------------------------------------------------------------------------

const {
    validateDoiInput,
    updateDoiDisplay,
    DOI_PATTERN,
    removeCoAuthor,
    profileMenuItem,
    canRemoveReviewer,
    getDoiForm,
    removeDoi,
    alertPaperDateRefusal,
    getPublicationDateForm,
    getVersionEditingForm,
    getRevisionDeadlineForm,
    getEditingPopover,
    refreshPaperHistory,
} = require('../../../public/js/administratepaper/view');
const { createJQueryStub, createDeferred } = require('../helpers/jquery-dom-stub');
const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');

const getLoadingErrorAlert = loadGetLoadingErrorAlert();

// ---------------------------------------------------------------------------
// DOI_PATTERN
// ---------------------------------------------------------------------------

describe('DOI_PATTERN', () => {
    test('is a RegExp', () => {
        expect(DOI_PATTERN).toBeInstanceOf(RegExp);
    });

    const valid = [
        '10.1234/suffix',
        '10.18452/23693',
        '10.1000/xyz123',
        '10.9999/ABC-DEF',
        '10.12345/a.b_c;d(e)f',
        '10.1234/UPPER',
        '10.1234/lower',
    ];
    valid.forEach(doi => {
        test(`accepts valid DOI: ${doi}`, () => {
            expect(DOI_PATTERN.test(doi)).toBe(true);
        });
    });

    const invalid = [
        '',
        'not-a-doi',
        '10/nodot',
        '10.12/too-short-prefix', // fewer than 4 digits after 10.
        '10.1234', // missing suffix after slash
        '20.1234/suffix', // must start with 10.
        '10.abc/suffix', // non-numeric registrant
    ];
    invalid.forEach(doi => {
        test(`rejects invalid DOI: "${doi}"`, () => {
            expect(DOI_PATTERN.test(doi)).toBe(false);
        });
    });

    test('unescaped dot does not match arbitrary character', () => {
        // "10X1234/suffix" must NOT match — the dot must be literal.
        expect(DOI_PATTERN.test('10X1234/suffix')).toBe(false);
    });
});

// ---------------------------------------------------------------------------
// validateDoiInput
// ---------------------------------------------------------------------------

describe('validateDoiInput', () => {
    describe('empty / missing value', () => {
        test('empty string is invalid', () => {
            const result = validateDoiInput('');
            expect(result.valid).toBe(false);
            expect(result.error).toMatch(/empty/i);
        });

        test('empty string returns a non-empty error message', () => {
            expect(validateDoiInput('').error).toBeTruthy();
        });
    });

    describe('format mismatch', () => {
        test('plain text is invalid', () => {
            const result = validateDoiInput('not-a-doi');
            expect(result.valid).toBe(false);
            expect(result.error).toBeTruthy();
        });

        test('missing slash is invalid', () => {
            expect(validateDoiInput('10.1234').valid).toBe(false);
        });

        test('too-short registrant is invalid', () => {
            // registrant must have 4–9 digits; "10.12/suffix" has only 2
            expect(validateDoiInput('10.12/suffix').valid).toBe(false);
        });

        test('wrong prefix is invalid', () => {
            expect(validateDoiInput('11.1234/suffix').valid).toBe(false);
        });

        test('error message for format mismatch mentions expected format', () => {
            const { error } = validateDoiInput('not-a-doi');
            expect(error).toMatch(/10\./);
        });
    });

    describe('valid DOI', () => {
        test('standard DOI is valid', () => {
            const result = validateDoiInput('10.1234/suffix');
            expect(result.valid).toBe(true);
            expect(result.error).toBe('');
        });

        test('DOI with complex suffix is valid', () => {
            expect(validateDoiInput('10.18452/23693').valid).toBe(true);
        });

        test('DOI with uppercase suffix is valid (case-insensitive)', () => {
            expect(validateDoiInput('10.1234/UPPERCASE').valid).toBe(true);
        });

        test('DOI with lowercase suffix is valid', () => {
            expect(validateDoiInput('10.1234/lowercase').valid).toBe(true);
        });

        test('valid result has empty error string', () => {
            expect(validateDoiInput('10.1234/suffix').error).toBe('');
        });
    });
});

// ---------------------------------------------------------------------------
// updateDoiDisplay
// ---------------------------------------------------------------------------

describe('updateDoiDisplay', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    test('sets textContent of #doi-link with leading non-breaking space', () => {
        document.body.innerHTML = '<span id="doi-link"></span>';
        updateDoiDisplay('10.1234/test');
        expect(document.getElementById('doi-link').textContent).toBe(
            '\u00A0' + '10.1234/test'
        );
    });

    test('sets textContent of div.paper-doi a', () => {
        document.body.innerHTML =
            '<div class="paper-doi"><a href="#">old</a></div>';
        updateDoiDisplay('10.1234/test');
        expect(document.querySelector('div.paper-doi a').textContent).toBe(
            '10.1234/test'
        );
    });

    test('updates both elements when both are present', () => {
        document.body.innerHTML =
            '<span id="doi-link"></span>' +
            '<div class="paper-doi"><a href="#">old</a></div>';
        updateDoiDisplay('10.5678/new-doi');
        expect(document.getElementById('doi-link').textContent).toBe(
            '\u00A010.5678/new-doi'
        );
        expect(document.querySelector('div.paper-doi a').textContent).toBe(
            '10.5678/new-doi'
        );
    });

    test('does not throw when #doi-link is absent', () => {
        document.body.innerHTML =
            '<div class="paper-doi"><a href="#">old</a></div>';
        expect(() => updateDoiDisplay('10.1234/test')).not.toThrow();
    });

    test('does not throw when div.paper-doi a is absent', () => {
        document.body.innerHTML = '<span id="doi-link"></span>';
        expect(() => updateDoiDisplay('10.1234/test')).not.toThrow();
    });

    test('does not throw when both elements are absent', () => {
        expect(() => updateDoiDisplay('10.1234/test')).not.toThrow();
    });

    test('uses textContent — HTML tags are treated as plain text (XSS safety)', () => {
        document.body.innerHTML =
            '<span id="doi-link"></span>' +
            '<div class="paper-doi"><a href="#"></a></div>';
        const xssPayload = '10.1234/<img onerror=alert(1)>';
        updateDoiDisplay(xssPayload);

        const doiLink = document.getElementById('doi-link');
        // The value must be stored as text; no <img> element must be created.
        expect(doiLink.children).toHaveLength(0);
        expect(doiLink.textContent).toContain('<img');
    });
});

describe('removeCoAuthor', () => {
    beforeEach(() => {
        // journal prefix of the path-based routing (manager.episciences.org/<rvcode>/)
        global.JS_PREFIX_URL = '/epijinfo/';
        global.fetch = jest.fn().mockResolvedValue({ ok: true });
        document.head.innerHTML =
            '<meta name="csrf-token" content="session-token">';
    });

    afterEach(() => {
        delete global.JS_PREFIX_URL;
        document.head.innerHTML = '';
    });

    test('posts the co-author to remove as an AJAX request', async () => {
        await removeCoAuthor(12, 34, 5);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/epijinfo/administratepaper/ajaxrequestremovecoauthor');
        expect(options.method).toBe('POST');
        expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(Object.fromEntries(options.body)).toEqual({
            docId: '12',
            uid: '34',
            rvid: '5',
        });
    });

    test('sends the session request token', async () => {
        await removeCoAuthor(12, 34, 5);

        const [, options] = global.fetch.mock.calls[0];
        expect(options.headers['X-CSRF-Token']).toBe('session-token');
    });

    test('sends an empty token when the page has none (rejected server-side)', async () => {
        document.head.innerHTML = '';

        await removeCoAuthor(12, 34, 5);

        const [, options] = global.fetch.mock.calls[0];
        expect(options.headers['X-CSRF-Token']).toBe('');
    });

    test('does not throw on a network error', async () => {
        global.fetch = jest.fn().mockRejectedValue(new Error('offline'));

        await expect(removeCoAuthor(12, 34, 5)).resolves.toBeUndefined();
    });

    test('tells the user when the removal is refused', async () => {
        global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 403 });
        const alertSpy = jest
            .spyOn(window, 'alert')
            .mockImplementation(() => {});

        await removeCoAuthor(12, 34, 5);

        expect(alertSpy).toHaveBeenCalledWith('Une erreur est survenue.');
        alertSpy.mockRestore();
    });

    test('does not alert when the removal succeeds', async () => {
        const alertSpy = jest
            .spyOn(window, 'alert')
            .mockImplementation(() => {});

        await removeCoAuthor(12, 34, 5);

        expect(alertSpy).not.toHaveBeenCalled();
        alertSpy.mockRestore();
    });
});

// ---------------------------------------------------------------------------
// profileMenuItem
// ---------------------------------------------------------------------------

describe('canRemoveReviewer', () => {
    test.each([
        ['pending', 0, false, true],
        // removing the reviewer cancels the expired invitation and stops its reminder
        ['expired', 0, false, true],
        // reviewer invited again since: removing them would cancel the newer invitation
        ['expired', 0, true, false],
        ['active', 0, false, true],
        ['uninvited', 0, false, true],
        ['active', 1, false, false],
        ['active', 2, false, false],
        ['uninvited', 1, false, false],
        ['declined', 0, false, false],
        ['cancelled', 0, false, false],
        ['inactive', 0, false, false],
    ])(
        'status %s, report status %i, invited again %s: %s',
        (status, rating, reinvited, expected) => {
            expect(canRemoveReviewer(status, rating, reinvited)).toBe(
                expected
            );
        }
    );

    test('the invited again flag defaults to false', () => {
        expect(canRemoveReviewer('expired', 0)).toBe(true);
    });
});

describe('profileMenuItem', () => {
    function button(attributes) {
        const element = document.createElement('button');
        Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
        return element;
    }

    test('no item when the server gave no profile URL (profile not visible)', () => {
        expect(profileMenuItem(button({ 'data-uid': '42' }))).toBe('');
    });

    test('the item opens the profile dialog with the URLs built by the server', () => {
        const container = document.createElement('ul');
        container.innerHTML = profileMenuItem(
            button({
                'data-profile-url': '/rvcode/user/view/uuid/0f8fad5b-d9cb-469f-a165-70867728950e',
                'data-profile-card': '/rvcode/user/card/uuid/0f8fad5b-d9cb-469f-a165-70867728950e',
            })
        );

        const link = container.querySelector('a');
        expect(link.getAttribute('href')).toBe('/rvcode/user/view/uuid/0f8fad5b-d9cb-469f-a165-70867728950e');
        expect(link.dataset.profileCard).toBe('/rvcode/user/card/uuid/0f8fad5b-d9cb-469f-a165-70867728950e');
        expect(link.hasAttribute('data-profile-dialog')).toBe(true);
        expect(link.hasAttribute('target')).toBe(false);
        expect(link.textContent.trim()).toBe('Voir le profil');
    });

    test('the URLs are escaped', () => {
        const html = profileMenuItem(button({ 'data-profile-url': '/x" onmouseover="alert(1)' }));

        expect(html).not.toContain('" onmouseover');
        expect(html).toContain('&quot;');
    });
});

/** Let the fetch promise chains of removeDoi / getDoiForm settle. */
async function flushPromises() {
    for (let i = 0; i < 6; i++) {
        await Promise.resolve();
    }
}

/** Fetch mock resolving with a JSON payload. */
function jsonResponse(payload) {
    return jest
        .fn()
        .mockResolvedValue({ ok: true, json: () => Promise.resolve(payload) });
}

/** A refused request: its status and an empty body */
function refusedResponse(status) {
    return jest.fn().mockResolvedValue({
        ok: false,
        status,
        json: () =>
            Promise.reject(new SyntaxError('Unexpected end of JSON input')),
    });
}

describe('removeDoi', () => {
    beforeEach(() => {
        // JS_PREFIX_URL is defined in the layout at the bottom of <body>; simulate it here.
        global.JS_PREFIX_URL = '/dev/';
        document.head.innerHTML =
            '<meta name="csrf-token" content="session-token">';
        document.body.innerHTML = `
            <div id="doi-status-loader" hidden></div>
            <span id="doi-link">10.1/abc</span>
            <div id="doi-status"></div>
            <button id="removeDoi">Cancel DOI</button>
        `;
    });

    afterEach(() => {
        delete global.JS_PREFIX_URL;
        document.head.innerHTML = '';
        document.body.innerHTML = '';
    });

    test('sends the session request token', async () => {
        global.fetch = jsonResponse({ success: true, error: '' });

        removeDoi(document.getElementById('removeDoi'), 1, 2, '10.1/abc');
        await flushPromises();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/dev/administratepaper/ajaxrequestremovedoi');
        expect(options.headers['X-CSRF-Token']).toBe('session-token');
    });

    test('still sends the request with an empty token when the meta is missing', async () => {
        document.head.innerHTML = '';
        global.fetch = jsonResponse({ success: true, error: '' });

        removeDoi(document.getElementById('removeDoi'), 1, 2, '10.1/abc');
        await flushPromises();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [, options] = global.fetch.mock.calls[0];
        expect(options.headers['X-CSRF-Token']).toBe('');
    });

    test('offers a reload button when the session has expired', async () => {
        global.fetch = jsonResponse({
            success: false,
            error: 'Your session has expired.',
            reload: true,
        });

        removeDoi(document.getElementById('removeDoi'), 1, 2, '10.1/abc');
        await flushPromises();

        const alert = document.querySelector('#doi-status .alert-danger');
        expect(alert.getAttribute('role')).toBe('alert');
        expect(alert.textContent).toContain('Your session has expired.');
        const button = alert.querySelector('button');
        expect(button).not.toBeNull();
        expect(button.type).toBe('button');
        expect(button.textContent).toBe('Recharger la page');
        // The DOI is left untouched.
        expect(document.getElementById('doi-link').textContent).toBe(
            '10.1/abc'
        );
    });

    test('replaces the previous alert and disables the button when the session has expired', async () => {
        global.fetch = jsonResponse({
            success: false,
            error: 'Your session has expired.',
            reload: true,
        });
        const button = document.getElementById('removeDoi');

        removeDoi(button, 1, 2, '10.1/abc');
        await flushPromises();
        removeDoi(button, 1, 2, '10.1/abc');
        await flushPromises();

        expect(
            document.querySelectorAll('#doi-status .alert-danger')
        ).toHaveLength(1);
        expect(button.disabled).toBe(true);
    });

    test('explains a refusal of the paper access check', async () => {
        global.fetch = refusedResponse(403);
        const button = document.getElementById('removeDoi');

        removeDoi(button, 1, 2, '10.1/abc');
        await flushPromises();

        const alert = document.querySelector('#doi-status .alert-danger');
        expect(alert.textContent).toContain(
            "Vous n'avez pas les droits suffisants pour modifier le DOI de cet article."
        );
        expect(alert.textContent).not.toContain('Network error');
        expect(button.disabled).toBe(false);
        expect(document.getElementById('doi-link').textContent).toBe(
            '10.1/abc'
        );
    });

    test('keeps the button enabled after another error', async () => {
        global.fetch = jsonResponse({ success: false, error: 'Not found' });
        const button = document.getElementById('removeDoi');

        removeDoi(button, 1, 2, '10.1/abc');
        await flushPromises();

        expect(button.disabled).toBe(false);
    });

    test('does not offer a reload button for other errors', async () => {
        global.fetch = jsonResponse({ success: false, error: 'Not found' });

        removeDoi(document.getElementById('removeDoi'), 1, 2, '10.1/abc');
        await flushPromises();

        expect(
            document.querySelector('#doi-status .alert-danger')
        ).not.toBeNull();
        expect(document.querySelector('#doi-status button')).toBeNull();
    });
});

describe('getDoiForm (DOI save)', () => {
    const formHtml = `
        <form action="/dev/administratepaper/savedoi">
            <input type="hidden" name="docid" value="7">
            <input type="text" name="doi" value="10.1234/abc">
            <button type="submit">Save</button>
        </form>`;

    /** Open the form (popover stubbed: the form is put in the DOM directly) and submit it. */
    async function submitDoiForm() {
        document.body.innerHTML =
            '<button id="editDoi">Edit</button>' + formHtml;
        global.getCommonForm = jest.fn(() => Promise.resolve(formHtml));
        getDoiForm(document.getElementById('editDoi'), 5);
        await flushPromises();

        const form = document.querySelector('form');
        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();
        return form;
    }

    beforeEach(() => {
        // JS_PREFIX_URL is defined in the layout at the bottom of <body>; simulate it here.
        global.JS_PREFIX_URL = '/dev/';
        document.head.innerHTML =
            '<meta name="csrf-token" content="session-token">';
    });

    afterEach(() => {
        delete global.JS_PREFIX_URL;
        document.head.innerHTML = '';
        document.body.innerHTML = '';
        delete global.getCommonForm;
    });

    test('sends the session request token', async () => {
        global.fetch = jsonResponse({ success: false, doi: '', error: 'x' });

        await submitDoiForm();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/dev/administratepaper/savedoi');
        expect(options.headers['X-CSRF-Token']).toBe('session-token');
    });

    test('still sends the request with an empty token when the meta is missing', async () => {
        document.head.innerHTML = '';
        global.fetch = jsonResponse({ success: false, doi: '', error: 'x' });

        await submitDoiForm();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [, options] = global.fetch.mock.calls[0];
        expect(options.headers['X-CSRF-Token']).toBe('');
    });

    test('offers a reload button and keeps the submit disabled when the session has expired', async () => {
        global.fetch = jsonResponse({
            success: false,
            doi: '',
            error: 'Your session has expired.',
            reload: true,
        });

        const form = await submitDoiForm();

        const error = form.querySelector('.doi-form-error');
        expect(error.getAttribute('role')).toBe('alert');
        expect(error.textContent).toContain('Your session has expired.');
        expect(error.querySelector('button[type="button"]')).not.toBeNull();
        expect(form.querySelector('[type="submit"]').disabled).toBe(true);
    });

    test('explains a refusal of the paper access check', async () => {
        global.fetch = refusedResponse(404);

        const form = await submitDoiForm();

        const error = form.querySelector('.doi-form-error');
        expect(error.textContent).toBe(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
        );
        expect(form.querySelector('[type="submit"]').disabled).toBe(false);
    });

    test('re-enables the submit without a reload button for other errors', async () => {
        global.fetch = jsonResponse({
            success: false,
            doi: '',
            error: 'Motif de DOI incorrect',
        });

        const form = await submitDoiForm();

        const error = form.querySelector('.doi-form-error');
        expect(error.textContent).toBe('Motif de DOI incorrect');
        expect(error.querySelector('button')).toBeNull();
        expect(form.querySelector('[type="submit"]').disabled).toBe(false);
    });
});

// ---------------------------------------------------------------------------
// alertPaperDateRefusal (publication date and revision deadline forms)
// ---------------------------------------------------------------------------

describe('alertPaperDateRefusal', () => {
    let alertMock;

    beforeEach(() => {
        alertMock = jest.spyOn(window, 'alert').mockImplementation(() => {});
    });

    afterEach(() => {
        alertMock.mockRestore();
    });

    test('alerts the message of the server', () => {
        alertPaperDateRefusal({ responseJSON: { message: 'Page expired' } });

        expect(alertMock).toHaveBeenCalledWith('Page expired');
    });

    test('alerts a generic message when the answer has none', () => {
        alertPaperDateRefusal({ responseText: '<html></html>' });

        expect(alertMock).toHaveBeenCalledWith('Une erreur est survenue.');
    });
});

// ---------------------------------------------------------------------------
// Popover forms: a second click on the same button closes the form
// ---------------------------------------------------------------------------

describe('popover forms closed by a second click', () => {
    // JS_PREFIX_URL is defined in the layout at the bottom of <body>; simulate it here.
    beforeEach(() => {
        global.JS_PREFIX_URL = '/';
    });

    afterEach(() => {
        delete global.JS_PREFIX_URL;
    });

    beforeEach(() => {
        // getCommonForm() answers false when the click closes the form opened by the same button
        global.getCommonForm = jest.fn(() => false);
    });

    afterEach(() => {
        delete global.getCommonForm;
    });

    test.each([
        ['getPublicationDateForm', () => getPublicationDateForm(document.createElement('button'), 1)],
        ['getVersionEditingForm', () => getVersionEditingForm(document.createElement('button'), 1)],
        ['getRevisionDeadlineForm', () => getRevisionDeadlineForm(document.createElement('button'), 1)],
        [
            'getEditingPopover',
            () => getEditingPopover(document.createElement('button'), 1, '/pre', '/post', 'target'),
        ],
    ])('%s does not request the form again', (_name, open) => {
        expect(open).not.toThrow();
        expect(global.getCommonForm).toHaveBeenCalledTimes(1);
    });
});

// ---------------------------------------------------------------------------
// refreshPaperHistory
// ---------------------------------------------------------------------------

describe('refreshPaperHistory', () => {
    // JS_PREFIX_URL is defined in the layout at the bottom of <body>; simulate it here.
    beforeEach(() => {
        global.JS_PREFIX_URL = '/';
    });

    afterEach(() => {
        delete global.JS_PREFIX_URL;
    });

    let request;

    beforeEach(() => {
        document.body.innerHTML =
            '<div id="history"><div class="panel-body">Previous history</div></div>';
        global.$ = createJQueryStub();
        global.getLoader = () => '<div class="loader"></div>';
        global.getLoadingErrorAlert = getLoadingErrorAlert;
        request = createDeferred();
        global.ajaxRequest = jest.fn(() => request);
    });

    afterEach(() => {
        global.$ = jQueryStub;
        global.getLoader = () => '';
        global.ajaxRequest = undefined;
        delete global.getLoadingErrorAlert;
    });

    test('displays the loaded history', () => {
        refreshPaperHistory(5);
        request.resolve('<p>History</p>');

        expect(global.ajaxRequest).toHaveBeenCalledWith('/administratepaper/displaylogs', { docid: 5 });
        expect(document.querySelector('#history .panel-body').innerHTML).toBe('<p>History</p>');
    });

    test('shows an error alert when the history cannot be loaded', () => {
        refreshPaperHistory(5);
        request.reject({ status: 404 }, 'error');

        const history = document.querySelector('#history .panel-body');
        expect(findLoadingErrorAlert(history)).not.toBeNull();
        expect(history.querySelector('.loader')).toBeNull();
    });
});
