/**
 * @jest-environment jsdom
 */

/**
 * Tests for the error display of the reviewer deadline modal
 * (public/js/administratepaper/updatedeadline-modal.js)
 */

global.translate = jest.fn(s => s);
// the page script runs its set-up on document ready: not needed by the tested function
global.$ = jest.fn(() => ({ ready: jest.fn() }));

const {
    showDeadlineError,
} = require('../../../public/js/administratepaper/updatedeadline-modal');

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
