const jQuery = require('jquery');

global.$ = global.jQuery = jQuery;
window.HTMLElement.prototype.scrollIntoView = jest.fn();

const {
    initReorderableDataTable,
} = require('../../../public/js/library/reorder-datatable');

function render() {
    document.body.innerHTML = `
        <div class="dataTables_wrapper">
            <table id="volumes"><tbody>
                ${['a', 'b', 'c']
                    .map(
                        (id, i) =>
                            `<tr id="${id}"><td><input class="reorder-position-input" value="${i + 1}"></td></tr>`
                    )
                    .join('')}
            </tbody></table>
        </div>`;
    const $table = jQuery('#volumes');
    initReorderableDataTable({ $table, dt: {}, sortUrl: '/volume/sort' });
    return $table;
}

const order = () => [...document.querySelectorAll('tbody tr')].map(tr => tr.id);

function pressEnter(input, init = {}) {
    input.value = '3';
    input.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, ...init })
    );
}

describe('position input of a reorderable DataTable', () => {
    test('moves the row on Enter', () => {
        render();

        pressEnter(document.querySelector('#a input'));

        expect(order()).toEqual(['b', 'c', 'a']);
    });

    test('ignores the Enter validating an IME composition', () => {
        render();

        pressEnter(document.querySelector('#a input'), { isComposing: true });

        expect(order()).toEqual(['a', 'b', 'c']);
    });

    test('ignores the Enter of an IME reported with keyCode 229', () => {
        render();

        pressEnter(document.querySelector('#a input'), { keyCode: 229 });

        expect(order()).toEqual(['a', 'b', 'c']);
    });
});
