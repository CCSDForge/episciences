'use strict';

/**
 * Error display of the reviewer removal and editor reassignment modals:
 * a refused request (403/405/404 with a JSON message) or a server error must be
 * shown in the modal, which stays open.
 */

const GENERIC_ERROR =
    "Une erreur interne s'est produite, veuillez recommencer.";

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

// Journal path prefix declared by the layout on the *-epi-manager branches
global.JS_PREFIX_URL = '/';

global.$ = jest.fn(selector =>
    typeof selector === 'string' ? element(selector) : { ready: jest.fn() }
);
global.$.ajax = jest.fn(options => ajaxCalls.push(options));
global.translate = jest.fn(s => s);
global.getCsrfToken = jest.fn().mockReturnValue('token');
global.getLoader = jest.fn().mockReturnValue('');
global.tinyMCE = { triggerSave: jest.fn() };

const removal = require('../../../public/js/administratepaper/reviewer-removal-modal');
const reassignment = require('../../../public/js/administratepaper/reassign-editor');

beforeEach(() => {
    ajaxCalls = [];
    elements = {};
});

describe.each([
    ['reviewer removal', removal],
    ['editor reassignment', reassignment],
])('%s modal', (name, script) => {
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
        expect(element('#modal-box').modal).not.toHaveBeenCalled();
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
        expect(element('#modal-box').modal).not.toHaveBeenCalled();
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

        expect(element('#modal-box').modal).toHaveBeenCalledWith('hide');
        expect(ajaxCalls.length).toBeGreaterThan(1);
    });
});
