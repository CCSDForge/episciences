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

describe('several reorderable DataTables sharing the reorder bar', () => {
    function renderTables() {
        const rows = prefix =>
            ['1', '2']
                .map(
                    (n, i) =>
                        `<tr id="${prefix}${n}"><td><input class="reorder-position-input" value="${i + 1}"></td></tr>`
                )
                .join('');
        document.body.innerHTML = `
            <div id="reorder-bar">
                <span id="reorder-changes"></span>
                <button id="reorder-cancel">Cancel</button>
                <button id="reorder-save"><span class="reorder-save__idle"></span><span class="reorder-save__busy"></span></button>
            </div>
            <div class="dataTables_wrapper"><table id="grid_3"><tbody>${rows('a')}</tbody></table></div>
            <div class="dataTables_wrapper"><table id="grid_4"><tbody>${rows('b')}</tbody></table></div>`;

        const dt = () => ({
            search: jest.fn(() => ''),
            page: { len: jest.fn(() => ({ draw: jest.fn() })) },
        });
        initReorderableDataTable({
            $table: jQuery('#grid_3'),
            dt: dt(),
            sortUrl: '/grid/sortcriterion',
            params: { rgid: 3 },
        });
        initReorderableDataTable({
            $table: jQuery('#grid_4'),
            dt: dt(),
            sortUrl: '/grid/sortcriterion',
            params: { rgid: 4 },
        });
    }

    afterEach(() => {
        jQuery(document).off('reorder:start reorder:end');
    });

    test('saves the order of the table in reorder mode only, with its parameters', () => {
        global.fetch = jest.fn(() => new Promise(() => {}));
        renderTables();

        jQuery('#grid_3 .reorder-position-input').first().trigger('focus');
        document.getElementById('reorder-save').click();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toBe('/grid/sortcriterion');
        expect(init.body.getAll('sorted[]')).toEqual(['a1', 'a2']);
        expect(init.body.get('rgid')).toBe('3');
    });

    test('locks the other tables until the reorder mode is cancelled', () => {
        renderTables();
        const otherInputs = () =>
            [
                ...document.querySelectorAll('#grid_4 .reorder-position-input'),
            ].map(input => input.disabled);

        jQuery('#grid_3 .reorder-position-input').first().trigger('focus');
        expect(otherInputs()).toEqual([true, true]);

        document.getElementById('reorder-cancel').click();
        expect(otherInputs()).toEqual([false, false]);
    });
});
