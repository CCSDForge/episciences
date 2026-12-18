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
    buildReviewerMenu,
    getDoiForm,
    removeDoi,
    alertPaperDateRefusal,
    getPublicationDateForm,
    getVersionEditingForm,
    getRevisionDeadlineForm,
    getEditingPopover,
    refreshPaperHistory,
    popoverFormContent,
    closePopoverForm,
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
        global.fetch = jest.fn().mockResolvedValue({ ok: true });
        document.head.innerHTML =
            '<meta name="csrf-token" content="session-token">';
    });

    afterEach(() => {
        document.head.innerHTML = '';
    });

    test('posts the co-author to remove as an AJAX request', async () => {
        await removeCoAuthor(12, 34, 5);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/administratepaper/ajaxrequestremovecoauthor');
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

describe('profileMenuItem', () => {
    function button(attributes) {
        const element = document.createElement('button');
        Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
        return element;
    }

    test('no item when the server gave no profile URL (profile not visible)', () => {
        expect(profileMenuItem(button({ 'data-uid': '42' }))).toBeNull();
    });

    test('the item opens the profile dialog with the URLs built by the server', () => {
        const item = profileMenuItem(
            button({
                'data-profile-url': '/rvcode/user/view/uuid/0f8fad5b-d9cb-469f-a165-70867728950e',
                'data-profile-card': '/rvcode/user/card/uuid/0f8fad5b-d9cb-469f-a165-70867728950e',
            })
        );

        const link = item.querySelector('a');
        expect(link.getAttribute('href')).toBe('/rvcode/user/view/uuid/0f8fad5b-d9cb-469f-a165-70867728950e');
        expect(link.dataset.profileCard).toBe('/rvcode/user/card/uuid/0f8fad5b-d9cb-469f-a165-70867728950e');
        expect(link.hasAttribute('data-profile-dialog')).toBe(true);
        expect(link.hasAttribute('target')).toBe(false);
        expect(link.textContent.trim()).toBe('Voir le profil');
    });

    test('the URLs stay attribute values', () => {
        const item = profileMenuItem(button({ 'data-profile-url': '/x" onmouseover="alert(1)' }));
        const link = item.querySelector('a');

        expect(link.getAttribute('href')).toBe('/x" onmouseover="alert(1)');
        expect(link.hasAttribute('onmouseover')).toBe(false);
    });
});

// ---------------------------------------------------------------------------
// buildReviewerMenu
// ---------------------------------------------------------------------------

describe('buildReviewerMenu', () => {
    function reviewerButton(attributes = {}) {
        const element = document.createElement('button');
        const defaults = {
            'data-docid': '12',
            'data-uid': '7',
            'data-by_uid': '3',
            'data-aid': '99',
            'data-tmp': '0',
            'data-status': 'active',
            'data-rating': '0',
            'data-can_be_reviewed': 'true',
        };
        Object.entries({ ...defaults, ...attributes }).forEach(([name, value]) =>
            element.setAttribute(name, value)
        );
        return element;
    }

    const hrefs = (menu) => Array.from(menu.querySelectorAll('a'), (a) => a.getAttribute('href'));

    test('items of an active reviewer who has not started the rating', () => {
        const menu = buildReviewerMenu(reviewerButton());

        expect(menu.className).toBe('context-menu');
        expect(hrefs(menu)).toEqual([
            '/administratemail/send/recipient/7/paper/12',
            '/administratepaper/updatedeadline/aid/99',
            '/administratepaper/removereviewer/aid/99',
            '/paper/rating?id=12&reviewer_uid=7&byUid=3',
        ]);
    });

    test('the modal items keep their width, without opener callback, and their icon is hidden', () => {
        const menu = buildReviewerMenu(reviewerButton());
        const deadline = menu.querySelector('a[href$="/updatedeadline/aid/99"]');

        expect(deadline.classList.contains('modal-opener')).toBe(true);
        expect(deadline.dataset.width).toBe('50%');
        // the content of the modal sets the handler of its "Valider" button
        expect(deadline.hasAttribute('data-callback')).toBe(false);
        expect(deadline.querySelector('.glyphicon').getAttribute('aria-hidden')).toBe('true');
        expect(deadline.textContent.trim()).toBe('Modifier la date limite de rendu de la relecture');
    });

    test('a completed rating can be reopened, not removed', () => {
        const menu = buildReviewerMenu(reviewerButton({ 'data-rating': '2' }));

        expect(hrefs(menu)).toEqual([
            '/administratemail/send/recipient/7/paper/12',
            '/administratepaper/refreshrating/id/12/reviewer_uid/7',
        ]);
    });

    test('an expired invitation can be sent again without inline handler', () => {
        document.body.innerHTML = '<form id="invitereviewer_form_12" method="post"></form>';
        const form = document.getElementById('invitereviewer_form_12');
        form.submit = jest.fn();
        const menu = buildReviewerMenu(reviewerButton({ 'data-status': 'expired' }));
        const reinvite = Array.from(menu.querySelectorAll('a')).find(
            (a) => a.textContent.trim() === 'Réinviter ce relecteur'
        );

        expect(reinvite.hasAttribute('onclick')).toBe(false);
        const click = new MouseEvent('click', { bubbles: true, cancelable: true });
        reinvite.dispatchEvent(click);

        expect(click.defaultPrevented).toBe(true);
        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(form.querySelector('input[type="hidden"][name="reinvite_uid"]').value).toBe('7');

        // A second click does not add a second field
        reinvite.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        expect(form.querySelectorAll('input[name="reinvite_uid"]')).toHaveLength(1);
    });

    test('an unregistered reviewer: tmp contact URL, no profile, uninvited removal', () => {
        const menu = buildReviewerMenu(
            reviewerButton({
                'data-tmp': '1',
                'data-status': 'uninvited',
                'data-profile-url': '/rvcode/user/view/uuid/x',
            })
        );

        expect(menu.querySelector('[data-profile-dialog]')).toBeNull();
        expect(hrefs(menu)).toContain('/administratemail/send/recipient/7/paper/12/tmp/1');
        expect(hrefs(menu)).toContain('/administratepaper/removereviewer/aid/99/status/uninvited');
    });

    test('no contact item for oneself, no review item when the paper cannot be reviewed', () => {
        const menu = buildReviewerMenu(
            reviewerButton({ 'data-by_uid': '7', 'data-can_be_reviewed': '' })
        );

        expect(hrefs(menu)).toEqual(['/administratepaper/removereviewer/aid/99']);
    });

    test('the translated texts are inserted as text', () => {
        const translateBefore = global.translate;
        global.translate = () => '<img src=x onerror=alert(1)>';

        const menu = buildReviewerMenu(reviewerButton());

        expect(menu.querySelector('img')).toBeNull();
        global.translate = translateBefore;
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
        document.head.innerHTML = '';
        document.body.innerHTML = '';
    });

    test('sends the session request token', async () => {
        global.fetch = jsonResponse({ success: true, error: '' });

        removeDoi(document.getElementById('removeDoi'), 1, 2, '10.1/abc');
        await flushPromises();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/administratepaper/ajaxrequestremovedoi');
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
        <form action="/administratepaper/savedoi">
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
        document.head.innerHTML =
            '<meta name="csrf-token" content="session-token">';
    });

    afterEach(() => {
        document.head.innerHTML = '';
        document.body.innerHTML = '';
        delete global.getCommonForm;
    });

    test('sends the session request token', async () => {
        global.fetch = jsonResponse({ success: false, doi: '', error: 'x' });

        await submitDoiForm();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/administratepaper/savedoi');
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

// ---------------------------------------------------------------------------
// Popover forms: content cleaned before insertion, closed without inline handler
// ---------------------------------------------------------------------------

describe('popoverFormContent', () => {
    afterEach(() => {
        delete global.DOMPurify;
    });

    test('keeps the form and its attributes, removes scripts and handlers', () => {
        global.DOMPurify = require('dompurify');
        const container = document.createElement('div');

        container.innerHTML = popoverFormContent(
            '<form action="/administratepaper/savepublicationdate" id="publication-date-form-12">' +
                '<input type="date" name="d" min="2024-01-01" max="2026-12-18" required>' +
                '<button type="button" class="js-popover-close" onclick="alert(1)">x</button>' +
                '<a href="javascript:alert(1)">y</a>' +
                '</form><script>window.popoverXss = true</script>'
        );

        const form = container.querySelector('form');
        expect(form.getAttribute('action')).toBe('/administratepaper/savepublicationdate');
        const input = form.querySelector('input');
        expect([input.min, input.max, input.required]).toEqual(['2024-01-01', '2026-12-18', true]);
        expect(container.querySelector('script')).toBeNull();
        expect(container.querySelector('[onclick]')).toBeNull();
        expect(container.querySelector('a').hasAttribute('href')).toBe(false);
        expect(container.querySelector('.js-popover-close')).not.toBeNull();
    });

    test('shows an error, not the unchecked form, without DOMPurify', () => {
        global.getLoadingErrorAlert = getLoadingErrorAlert;

        const html = popoverFormContent('<form><img src=x onerror=alert(1)></form>');

        expect(html).not.toContain('<form');
        expect(html).toContain('alert-danger');
        delete global.getLoadingErrorAlert;
    });
});

describe('closePopoverForm', () => {
    test('hides the popover of the close button and allows to open it again', () => {
        document.body.innerHTML =
            '<div class="popover" id="p1"><button type="button" class="js-popover-close"><span>x</span></button></div>' +
            '<div class="popover" id="p2"></div>';
        global.openedPopover = 12;
        document.addEventListener('click', closePopoverForm);

        document.querySelector('.js-popover-close span').click();

        expect(document.getElementById('p1').style.display).toBe('none');
        expect(document.getElementById('p2').style.display).toBe('');
        expect(global.openedPopover).toBeNull();
        document.removeEventListener('click', closePopoverForm);
    });
});

