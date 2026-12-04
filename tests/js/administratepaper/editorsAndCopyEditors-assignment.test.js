/**
 * @jest-environment jsdom
 */

/**
 * Tests for the refusal display of the editors and copy editors assignment forms
 * (public/js/administratepaper/editorsAndCopyEditors-assignment.js)
 */

const dataStore = new WeakMap();

// Minimal jQuery stand-in: the tested functions only use $(element).data()
global.$ = jest.fn(element => ({
    data(key, value) {
        const values = dataStore.get(element) || {};
        if (value === undefined) {
            return values[key];
        }
        values[key] = value;
        dataStore.set(element, values);
        return this;
    },
}));

const {
    rejectAssignment,
    showAssignmentError,
} = require('../../../public/js/administratepaper/editorsAndCopyEditors-assignment');

function buildForm() {
    document.body.innerHTML =
        '<form id="assign-editors"><input type="checkbox" name="editors[]" value="12"></form>';
    return document.getElementById('assign-editors');
}

describe('editors and copy editors assignment refusal', () => {
    test('shows the message sent by the server in an alert', () => {
        const form = buildForm();

        rejectAssignment(form, {
            result: false,
            message: 'Please reload this page',
        });

        const alert = form.querySelector('.assignment-error');
        expect(alert).not.toBeNull();
        expect(alert.getAttribute('role')).toBe('alert');
        expect(alert.classList.contains('alert-danger')).toBe(true);
        expect(alert.textContent).toBe('Please reload this page');
    });

    test('shows a generic message when the answer has none', () => {
        const form = buildForm();

        rejectAssignment(form, undefined);

        expect(form.querySelector('.assignment-error').textContent).toBe(
            'Une erreur est survenue.'
        );
    });

    test('lets the user submit the form again', () => {
        const form = buildForm();
        $(form).data('submitted', true);

        rejectAssignment(form, { message: 'Refused' });

        expect($(form).data('submitted')).toBe(false);
    });

    test('displays the message as text, not as HTML', () => {
        const form = buildForm();

        rejectAssignment(form, { message: '<img src=x onerror="alert(1)">' });

        expect(form.querySelector('img')).toBeNull();
        expect(form.querySelector('.assignment-error').textContent).toBe(
            '<img src=x onerror="alert(1)">'
        );
    });

    test('keeps a single alert and removes it with an empty message', () => {
        const form = buildForm();

        showAssignmentError(form, 'First');
        showAssignmentError(form, 'Second');

        expect(form.querySelectorAll('.assignment-error')).toHaveLength(1);
        expect(form.querySelector('.assignment-error').textContent).toBe(
            'Second'
        );

        showAssignmentError(form, '');

        expect(form.querySelector('.assignment-error')).toBeNull();
    });
});
