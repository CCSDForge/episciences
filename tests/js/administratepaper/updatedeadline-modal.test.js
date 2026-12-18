/**
 * @jest-environment jsdom
 */

/**
 * Tests for the error display of the reviewer deadline modal
 * (public/js/administratepaper/updatedeadline-modal.js)
 */

global.translate = jest.fn(s => s);
// the page script runs its set-up on document ready: not needed by the tested functions
const ajaxCalls = [];
const rows = { find: jest.fn() };
global.$ = jest.fn(selector =>
    typeof selector === 'string' && selector.startsWith('#invitation-')
        ? rows
        : {
              ready: jest.fn(),
              attr: jest
                  .fn()
                  .mockReturnValue('/administratepaper/savedeadline'),
              serialize: jest.fn().mockReturnValue('aid=99'),
          }
);
global.$.ajax = jest.fn(options => ajaxCalls.push(options));
global.tinyMCE = { triggerSave: jest.fn() };
global.refreshPaperHistory = jest.fn();
global.closeModal = jest.fn();
global.setModalSubmitHandler = jest.fn();

const {
    submitDeadlineUpdate,
    showDeadlineError,
} = require('../../../public/js/administratepaper/updatedeadline-modal');

// handlers set when the script ran (the mocks are cleared before each test)
const submitHandlers = global.setModalSubmitHandler.mock.calls.map(
    call => call[0]
);

function buildModal() {
    document.body.innerHTML =
        '<div id="modal-box">' +
        '<form id="deadline-form"></form>' +
        '<div class="row errors" style="display: none">' +
        '<span class="errors-label">Erreurs</span>' +
        '<span class="errors-message"></span>' +
        '</div>' +
        '</div>';
    return document.getElementById('modal-box');
}

describe('reviewer deadline modal submission', () => {
    beforeEach(() => {
        ajaxCalls.length = 0;
        global.closeModal.mockClear();
        rows.find.mockReturnValue({
            html: jest.fn().mockReturnValue({ fadeIn: jest.fn() }),
        });
    });

    test('is the handler of the "Valider" button of the modal', () => {
        expect(submitHandlers).toEqual([submitDeadlineUpdate]);
    });

    test('closes the modal and refreshes the history once saved', () => {
        submitDeadlineUpdate();
        ajaxCalls[0].success({ status: 1, docId: 12, id: 99, deadline: 'x' });

        expect(ajaxCalls[0].type).toBe('POST');
        expect(global.refreshPaperHistory).toHaveBeenCalledWith(12);
        expect(global.closeModal).toHaveBeenCalled();
    });

    test('keeps the modal open and shows the error of a refused request', () => {
        const modal = buildModal();

        submitDeadlineUpdate();
        ajaxCalls[0].error({ responseJSON: { message: 'Refused' } });

        expect(global.closeModal).not.toHaveBeenCalled();
        expect(modal.querySelector('.errors-message').textContent).toBe(
            '* Refused'
        );
    });
});

describe('reviewer deadline modal errors', () => {
    test('shows the message sent by the server and announces it', () => {
        const modal = buildModal();

        showDeadlineError(modal, 'Please reload this page and try again.');

        const errors = modal.querySelector('.errors');
        expect(errors.style.display).toBe('block');
        expect(errors.getAttribute('role')).toBe('alert');
        expect(modal.querySelector('.errors-message').textContent).toBe(
            '* Please reload this page and try again.'
        );
    });

    test('shows a generic message when the answer has none', () => {
        const modal = buildModal();

        showDeadlineError(modal, undefined);

        expect(modal.querySelector('.errors-message').textContent).toBe(
            '* Une erreur est survenue.'
        );
    });

    test('displays the message as text, not as HTML', () => {
        const modal = buildModal();

        showDeadlineError(modal, '<img src=x onerror="alert(1)">');

        expect(modal.querySelector('img')).toBeNull();
        expect(modal.querySelector('.errors-message').textContent).toBe(
            '* <img src=x onerror="alert(1)">'
        );
    });

    test('does nothing without the modal', () => {
        expect(() => showDeadlineError(null, 'message')).not.toThrow();
    });
});
