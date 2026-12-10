/**
 * @jest-environment jsdom
 */

/**
 * Tests for the refusal display of the editors and copy editors assignment forms
 * (public/js/administratepaper/editorsAndCopyEditors-assignment.js)
 */

const dataStore = new WeakMap();

// Minimal jQuery stand-in: the tested functions only use $(element).data()
// Journal path prefix declared by the layout on the *-epi-manager branches
global.JS_PREFIX_URL = '/';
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
    getAssignUserForm,
    getRefusedMonitoringForm,
    rejectAssignment,
    showAssignmentError,
} = require('../../../public/js/administratepaper/editorsAndCopyEditors-assignment');
const {
    createJQueryStub,
    createDeferred,
} = require('../helpers/jquery-dom-stub');
const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');

const getLoadingErrorAlert = loadGetLoadingErrorAlert();
const simple$ = global.$;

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

describe('editors and copy editors blocks that cannot be loaded', () => {
    let ajaxRequests;

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="block">
                <div class="copyeditors">
                    <button id="copyeditors" class="popover-link">Assign</button>
                </div>
            </div>
            <div id="history"><div class="panel-body"></div></div>`;
        global.$ = createJQueryStub();
        global.getLoader = jest.fn(() => '<div class="loader"></div>');
        global.getLoadingErrorAlert = getLoadingErrorAlert;
        global.refreshPaperHistory = jest.fn();
        ajaxRequests = [];
        global.ajaxRequest = jest.fn(() => {
            const request = createDeferred();
            ajaxRequests.push(request);
            return request;
        });
    });

    afterEach(() => {
        global.$ = simple$;
        delete global.ajaxRequest;
        delete global.refreshPaperHistory;
    });

    function openAssignmentForm() {
        const button = document.getElementById('copyeditors');
        getAssignUserForm(button, 7, 3, 'false');
        return { button, formRequest: $.ajax.mock.results[0].value };
    }

    function popoverContent() {
        return document.querySelector('.popover .popover-content');
    }

    test('shows an error alert in the popover when the form cannot be loaded', () => {
        const { formRequest } = openAssignmentForm();

        formRequest.reject({ status: 404 }, 'error');

        expect(findLoadingErrorAlert(popoverContent())).not.toBeNull();
        expect(popoverContent().querySelector('.loader')).toBeNull();
    });

    test('shows nothing when the loading stops because the popover is closed', () => {
        const { button, formRequest } = openAssignmentForm();

        $(button).popover('destroy');

        expect(formRequest.abort).toHaveBeenCalled();
        expect(findLoadingErrorAlert(document.body)).toBeNull();
    });

    test('shows nothing when the popover is gone before the answer', () => {
        const { button, formRequest } = openAssignmentForm();
        $(button).removeData('bs.popover');

        formRequest.reject({ status: 500 }, 'error');

        expect(findLoadingErrorAlert(document.body)).toBeNull();
    });

    test('shows an error alert when the assigned users cannot be refreshed', () => {
        const { formRequest } = openAssignmentForm();
        formRequest.resolve(
            '<form id="assign-copyeditors"><input type="checkbox" name="copyeditors[]" value="12" checked></form>'
        );

        document
            .getElementById('assign-copyeditors')
            .dispatchEvent(new Event('submit', { cancelable: true }));
        ajaxRequests[0].resolve({ result: true });
        ajaxRequests[1].reject({ status: 404 }, 'error');

        const block = document.getElementById('block');
        expect(findLoadingErrorAlert(block)).not.toBeNull();
        expect(block.querySelector('.loader')).toBeNull();
        expect(global.refreshPaperHistory).toHaveBeenCalledWith(7);
    });

    test('shows an error alert after the editors when the monitoring decline form cannot be loaded', () => {
        document.body.innerHTML = '<div id="editors"></div>';

        getRefusedMonitoringForm(7);
        $.ajax.mock.results[0].value.reject({ status: 404 }, 'error');

        const container = document.getElementById('editors').nextElementSibling;
        expect(findLoadingErrorAlert(container)).not.toBeNull();
    });

    test('keeps a single error alert when the monitoring decline form fails to load again', () => {
        document.body.innerHTML = '<div id="editors"></div>';

        getRefusedMonitoringForm(7);
        $.ajax.mock.results[0].value.reject({ status: 404 }, 'error');
        getRefusedMonitoringForm(7);
        $.ajax.mock.results[1].value.reject({ status: 500 }, 'error');

        const alerts = document.querySelectorAll('.alert.alert-danger[role="alert"]');
        expect(alerts).toHaveLength(1);
        expect(alerts[0].textContent).toContain("n'a pas pu être chargé");
    });

    test('removes the error alert once the monitoring decline form loads', () => {
        document.body.innerHTML = '<div id="editors"></div>';

        getRefusedMonitoringForm(7);
        $.ajax.mock.results[0].value.reject({ status: 404 }, 'error');
        getRefusedMonitoringForm(7);
        $.ajax.mock.results[1].value.resolve('<form id="refused-monitoring-form"></form>');

        expect(findLoadingErrorAlert(document.body)).toBeNull();
        expect(document.getElementById('refused-monitoring-form')).not.toBeNull();
    });
});
