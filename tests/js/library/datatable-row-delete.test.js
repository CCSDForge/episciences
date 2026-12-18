const jQuery = require('jquery');

global.$ = global.jQuery = jQuery;
global.window.jQuery = jQuery;
require('datatables.net')(window, jQuery);

const { axe } = require('../helpers/axe');
const toast = require('../../../assets/toast');
const {
    removeDataTableRow,
} = require('../../../public/js/library/datatable-row-delete');

function render(names, { caption = true, pageLength = 10 } = {}) {
    document.body.innerHTML = `
        <table id="localUsers">
            ${caption ? '<caption>Users</caption>' : ''}
            <thead><tr><th>Name</th><th>Actions</th></tr></thead>
            <tbody>
                ${names
                    .map(
                        (name, i) =>
                            `<tr id="localUsers_${i + 1}"><td>${name}</td>` +
                            `<td><button type="button">Delete ${name}</button></td></tr>`
                    )
                    .join('')}
            </tbody>
        </table>`;
    jQuery('#localUsers').DataTable({ ordering: false, pageLength });
    return document.getElementById('localUsers');
}

const rowIds = table => [...table.tBodies[0].rows].map(row => row.id);

describe('removeDataTableRow', () => {
    beforeEach(() => {
        jest.useFakeTimers();
        window.toast = toast;
    });

    afterEach(() => {
        jest.clearAllTimers();
        jest.useRealTimers();
        delete window.toast;
    });

    test('removes the row and moves the focus to the next one', () => {
        const table = render(['Ada', 'Grace', 'Alan']);

        const target = removeDataTableRow(
            document.getElementById('localUsers_2')
        );

        expect(rowIds(table)).toEqual(['localUsers_1', 'localUsers_3']);
        expect(target.id).toBe('localUsers_3');
        expect(document.activeElement).toBe(target);
        expect(target.getAttribute('tabindex')).toBe('-1');
    });

    test('moves the focus to the row brought from the next page', () => {
        const table = render(['Ada', 'Grace', 'Alan'], { pageLength: 2 });

        removeDataTableRow(document.getElementById('localUsers_2'));

        expect(rowIds(table)).toEqual(['localUsers_1', 'localUsers_3']);
        expect(document.activeElement.id).toBe('localUsers_3');
    });

    test('moves the focus to the previous row when the last one is removed', () => {
        render(['Ada', 'Grace']);

        removeDataTableRow(document.getElementById('localUsers_2'));

        expect(document.activeElement.id).toBe('localUsers_1');
    });

    test('moves the focus to the caption when the table is empty', () => {
        const table = render(['Ada']);

        removeDataTableRow(document.getElementById('localUsers_1'));

        expect(document.activeElement).toBe(table.caption);
    });

    test('moves the focus to the table without caption', () => {
        const table = render(['Ada'], { caption: false });

        removeDataTableRow(document.getElementById('localUsers_1'));

        expect(document.activeElement).toBe(table);
    });

    test('announces the deletion in the polite live region', () => {
        render(['Ada', 'Grace']);

        removeDataTableRow(document.getElementById('localUsers_1'));
        jest.advanceTimersByTime(100);

        expect(
            document.getElementById('toast-announcer-polite').textContent
        ).toBe('Ligne supprimée');
    });

    test('has no accessibility violation after the deletion', async () => {
        render(['Ada', 'Grace']);
        removeDataTableRow(document.getElementById('localUsers_1'));
        jest.useRealTimers();

        expect(await axe(document.body)).toHaveNoViolations();
    });
});
