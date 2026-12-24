'use strict';

/**
 * Error alert of public/js/functions.js shown in place of a content that
 * could not be loaded, and its use by the modal loaded from a URL.
 */

const { createJQueryStub } = require('./helpers/jquery-dom-stub');
const { findLoadingErrorAlert } = require('./helpers/loading-error-alert');

let $;
let functions;

function buildModal() {
    document.body.innerHTML = `
        <div id="modal-box">
            <h4 class="modal-title"></h4>
            <div class="modal-body"></div>
            <div class="modal-footer"><button id="submit-modal">OK</button></div>
        </div>`;
}

beforeEach(() => {
    buildModal();
    $ = createJQueryStub();
    $.url = jest.fn(url => ({
        param: () => ({ docid: '12' }),
        attr: () => url.split('?')[0],
    }));
    global.$ = $;
    global.jQuery = $;
    global.getLoader = jest.fn(() => '<div class="loader"></div>');
    jest.isolateModules(() => {
        functions = require('../../public/js/functions');
    });
});

afterEach(() => {
    delete global.jQuery;
});

describe('getLoadingErrorAlert', () => {
    function renderAlert(status) {
        const container = document.createElement('div');
        container.innerHTML = functions.getLoadingErrorAlert(status);
        return findLoadingErrorAlert(container);
    }

    test('returns an alert announced to assistive technologies', () => {
        expect(renderAlert(403)).not.toBeNull();
    });

    test.each([403, 404])('tells that the content is unknown or not allowed (HTTP %i)', status => {
        expect(renderAlert(status).textContent).toBe(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter. Rechargez la page et réessayez."
        );
    });

    test.each([500, 0, undefined])('tells that the content could not be loaded (HTTP %p)', status => {
        expect(renderAlert(status).textContent).toBe(
            "Ce contenu n'a pas pu être chargé. Rechargez la page et réessayez."
        );
    });

    test('displays the translated message as text', () => {
        const previousTranslate = global.translate;
        global.translate = () => '<img src=x>';
        try {
            const container = document.createElement('div');
            container.innerHTML = functions.getLoadingErrorAlert(404);

            expect(container.querySelector('img')).toBeNull();
            expect(container.textContent).toBe('<img src=x> <img src=x>');
        } finally {
            global.translate = previousTranslate;
        }
    });
});

describe('openModal with a URL', () => {
    function openFromUrl() {
        functions.openModal(
            '/administratepaper/form?docid=12',
            'Title',
            {},
            {
                target: null,
            }
        );
        return $.ajax.mock.results[0].value;
    }

    test('displays the loaded content', () => {
        openFromUrl().resolve('<form id="loaded"></form>');

        expect(
            document.querySelector('#modal-box .modal-body #loaded')
        ).not.toBeNull();
        expect(document.getElementById('submit-modal').style.display).toBe('');
    });

    test('hides the submit button when the loaded content has nothing to submit', () => {
        openFromUrl().resolve(
            '<p class="text-danger" data-modal-hide-submit>Not available</p>'
        );

        expect(document.getElementById('submit-modal').style.display).toBe(
            'none'
        );
    });

    test('shows the submit button again when the modal is reopened', () => {
        const submitButton = document.getElementById('submit-modal');
        openFromUrl().resolve('<p data-modal-hide-submit>Not available</p>');
        expect(submitButton.style.display).toBe('none');

        openFromUrl();
        $.ajax.mock.results[1].value.resolve('<form id="loaded"></form>');

        expect(document.getElementById('loaded')).not.toBeNull();
        expect(submitButton.style.display).toBe('');
    });

    test('shows an error alert and hides the submit button when the content cannot be loaded', () => {
        openFromUrl().reject({ status: 404 }, 'error');

        const body = document.querySelector('#modal-box .modal-body');
        expect(findLoadingErrorAlert(body)).not.toBeNull();
        expect(body.querySelector('.loader')).toBeNull();
        expect(document.getElementById('submit-modal').style.display).toBe(
            'none'
        );
    });
});

/**
 * Opens the modal
 * @returns {object|null} request loading its content, settled by the test
 */
function open(url, params = {}) {
    functions.openModal(url, 'Title', params, { target: null });
    return url ? $.ajax.mock.results.at(-1).value : null;
}

function submitButton() {
    return document.getElementById('submit-modal');
}

describe('submit button while the content of the modal is loading', () => {
    test('is disabled until the content is loaded', () => {
        const request = open('/administratepaper/form?docid=12');
        expect(submitButton().disabled).toBe(true);

        request.resolve('<form id="loaded"></form>');
        expect(submitButton().disabled).toBe(false);
    });

    test('stays disabled when the loaded content disables it', () => {
        // Stands for a script of the loaded content, run when it is inserted
        customElements.define(
            'disable-submit',
            class extends HTMLElement {
                connectedCallback() {
                    submitButton().disabled = true;
                }
            }
        );

        open('/submit/form?docid=12').resolve(
            '<disable-submit></disable-submit>'
        );

        expect(submitButton().disabled).toBe(true);
    });

    test('is enabled when the modal is reopened without a URL', () => {
        open('/administratepaper/form?docid=12');

        open(null, { content: '<p>Local content</p>' });

        expect(submitButton().disabled).toBe(false);
    });
});

describe('answer to a previous opening of the modal', () => {
    const body = () => document.querySelector('#modal-box .modal-body');

    const lateAnswers = [
        [
            'a message without action',
            request => request.resolve('<p data-modal-hide-submit>Late</p>'),
        ],
        ['a form', request => request.resolve('<form id="late"></form>')],
        ['an error', request => request.reject({ status: 404 }, 'error')],
    ];

    test.each(lateAnswers)(
        'is ignored after the content of the last opening: %s',
        (name, answer) => {
            const previous = open('/administratepaper/first?docid=12');
            const last = open('/administratepaper/last?docid=12');

            last.resolve('<form id="loaded"></form>');
            answer(previous);

            expect(body().innerHTML).toBe('<form id="loaded"></form>');
            expect(submitButton().style.display).toBe('');
            expect(submitButton().disabled).toBe(false);
        }
    );

    test.each(lateAnswers)(
        'is ignored while the last opening is loading: %s',
        (name, answer) => {
            const previous = open('/administratepaper/first?docid=12');
            const last = open('/administratepaper/last?docid=12');

            answer(previous);
            expect(body().querySelector('.loader')).not.toBeNull();
            expect(submitButton().disabled).toBe(true);

            last.resolve('<form id="loaded"></form>');
            expect(body().innerHTML).toBe('<form id="loaded"></form>');
            expect(submitButton().style.display).toBe('');
        }
    );

    test('is ignored when the modal was reopened without a URL', () => {
        const previous = open('/administratepaper/first?docid=12');
        open(null, { content: '<p>Local content</p>' });

        previous.resolve('<form id="late"></form>');

        expect(body().innerHTML).toBe('<p>Local content</p>');
    });
});
