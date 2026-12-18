'use strict';

/**
 * Error display of the reviewer removal and editor reassignment modals:
 * a refused request (403/405/404 with a JSON message) or a server error must be
 * shown in the modal, which stays open.
 */

const GENERIC_ERROR =
    "Une erreur interne s'est produite, veuillez recommencer.";

const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');

let ajaxCalls;
let elements;

/**
 * Minimal jQuery stand-in: records the calls on each selector.
 */
function element(selector) {
    if (!elements[selector]) {
        elements[selector] = {
            text: jest.fn(),
            html: jest.fn(),
            hide: jest.fn(),
            fadeIn: jest.fn(),
            modal: jest.fn(),
            remove: jest.fn(),
            attr: jest.fn().mockReturnValue('/administratepaper/save'),
            serialize: jest.fn().mockReturnValue('docid=55'),
            url: jest.fn().mockReturnValue({ param: () => '55' }),
        };
    }
    return elements[selector];
}

function wrap(selector) {
    if (typeof selector === 'string') {
        return element(selector);
    }
    // $(container) on an element already selected
    return elements && Object.values(elements).includes(selector)
        ? selector
        : { ready: jest.fn() };
}

global.$ = jest.fn(wrap);
global.$.ajax = jest.fn(options => ajaxCalls.push(options));
global.translate = jest.fn(s => s);
global.getCsrfToken = jest.fn().mockReturnValue('token');
global.getLoader = jest.fn().mockReturnValue('');
global.tinyMCE = { triggerSave: jest.fn() };
global.getLoadingErrorAlert = loadGetLoadingErrorAlert();
global.parseUrl = jest.fn(() => ({ param: () => '55' }));
global.closeModal = jest.fn();
global.setModalSubmitHandler = jest.fn();

const removalScript = require('../../../public/js/administratepaper/reviewer-removal-modal');
const reassignmentScript = require('../../../public/js/administratepaper/reassign-editor');
// handlers set when the scripts ran (the mocks are cleared before each test)
const submitHandlers = global.setModalSubmitHandler.mock.calls.map(
    call => call[0]
);
const removal = { submit: removalScript.submitReviewerRemoval };
const reassignment = { submit: reassignmentScript.submitEditorReassignment };

beforeEach(() => {
    global.closeModal.mockClear();
    ajaxCalls = [];
    elements = {};
    document.body.innerHTML =
        '<div id="modal-box"><form action="/administratepaper/save?docid=55"></form></div>' +
        '<form id="reviewer-removal-form" action="/administratepaper/save?docid=55"></form>';
});

describe.each([
    ['reviewer removal', removal],
    ['editor reassignment', reassignment],
])('%s modal', (name, script) => {
    test('is the handler of the "Valider" button of the modal', () => {
        expect(submitHandlers).toContain(script.submit);
    });

    test('posts as JSON with the CSRF token', () => {
        script.submit();

        expect(ajaxCalls[0].type).toBe('POST');
        expect(ajaxCalls[0].dataType).toBe('json');
        expect(ajaxCalls[0].headers['X-CSRF-Token']).toBe('token');
    });

    test('shows the message of a refused request and keeps the modal open', () => {
        script.submit();
        ajaxCalls[0].error({
            responseJSON: { status: 0, message: 'Please reload the page' },
        });

        expect(element('#modal-box .errors-message').text).toHaveBeenCalledWith(
            '* Please reload the page'
        );
        expect(element('#modal-box .errors').fadeIn).toHaveBeenCalled();
        expect(global.closeModal).not.toHaveBeenCalled();
    });

    test('shows a generic message when the server gives none', () => {
        script.submit();
        ajaxCalls[0].error({});

        expect(element('#modal-box .errors-message').text).toHaveBeenCalledWith(
            '* ' + GENERIC_ERROR
        );
    });

    test('shows the message of a 200 answer with status 0', () => {
        script.submit();
        ajaxCalls[0].success({ status: 0, message: 'Not allowed' });

        expect(element('#modal-box .errors-message').text).toHaveBeenCalledWith(
            '* Not allowed'
        );
        expect(global.closeModal).not.toHaveBeenCalled();
    });

    test('inserts the message as text, never as HTML', () => {
        script.submit();
        ajaxCalls[0].error({
            responseJSON: { message: '<img src=x onerror=alert(1)>' },
        });

        expect(
            element('#modal-box .errors-message').html
        ).not.toHaveBeenCalled();
    });

    test('closes the modal and refreshes the page on success', () => {
        script.submit();
        ajaxCalls[0].success({ status: 1 });

        expect(global.closeModal).toHaveBeenCalled();
        expect(ajaxCalls.length).toBeGreaterThan(1);
    });
});

describe.each([
    [
        'reviewer removal',
        removal,
        '/administratepaper/displayinvitations',
        '#reviewers',
    ],
    [
        'reviewer removal',
        removal,
        '/administratepaper/displaylogs',
        '#history .panel-body',
    ],
    [
        'editor reassignment',
        reassignment,
        '/administratepaper/displayeditors',
        '#editors',
    ],
])('%s modal, block %s', (name, script, refreshUrl, selector) => {
    test('shows an error alert when the block cannot be refreshed', () => {
        script.submit();
        ajaxCalls[0].success({ status: 1 });
        ajaxCalls
            .find(options => options.url === refreshUrl)
            .error({ status: 404 }, 'error');

        const html = element(selector).html;
        const block = document.createElement('div');
        block.innerHTML = html.mock.calls[html.mock.calls.length - 1][0];
        expect(findLoadingErrorAlert(block)).not.toBeNull();
    });
});
