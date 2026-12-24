/**
 * Grids page: the criteria can only be sorted when they are all listed.
 */
const { createJQueryStub } = require('../helpers/jquery-dom-stub');

const NOT_INITIALIZED =
    'cannot call methods on sortable prior to initialization';

describe('grid list', () => {
    const originals = {};
    let drawCallback;
    let counts;
    let sortable;

    beforeEach(() => {
        document.body.innerHTML = `
            <table class="dataTable">
                <thead><tr><th>Criterion</th></tr></thead>
                <tbody>
                    <tr><td><span class="handle"></span>First</td></tr>
                    <tr><td><span class="handle"></span>Second</td></tr>
                </tbody>
            </table>`;

        counts = { displayed: 2, total: 2 };
        sortable = jest.fn(function () {
            // as jQuery UI does
            if (!this.hasClass('ui-sortable')) {
                throw new Error(NOT_INITIALIZED);
            }
            return this;
        });

        const $ = createJQueryStub();
        Object.assign(Object.getPrototypeOf($(document)), {
            hasClass(name) {
                return this.elements.some(el => el.classList.contains(name));
            },
            toggleClass(name, state) {
                this.elements.forEach(el => el.classList.toggle(name, state));
                return this;
            },
            sortable,
            dataTable(options) {
                if (options) {
                    drawCallback = options.fnDrawCallback.bind(this[0]);
                }
                return {
                    fnSettings: () => ({
                        fnRecordsDisplay: () => counts.displayed,
                        fnRecordsTotal: () => counts.total,
                    }),
                };
            },
        });

        originals.$ = global.$;
        originals.createModalStructure = global.createModalStructure;
        global.$ = $;
        global.createModalStructure = jest.fn();
        jest.isolateModules(() => require('../../../public/js/grid/list.js'));
    });

    afterEach(() => {
        Object.assign(global, originals);
    });

    const draw = displayed => {
        counts.displayed = displayed;
        drawCallback();
    };
    const initSorting = () =>
        document.querySelector('tbody').classList.add('ui-sortable');
    const disabledHandles = () =>
        document.querySelectorAll('.handle.disabled').length;

    test('a filter kept from the last visit is drawn before the sorting is initialized', () => {
        expect(() => draw(1)).not.toThrow();

        expect(sortable).not.toHaveBeenCalled();
        expect(disabledHandles()).toBe(2);
    });

    test('filtering disables the sorting, clearing the filter enables it again', () => {
        initSorting();

        draw(1);
        expect(sortable).toHaveBeenLastCalledWith('disable');
        expect(disabledHandles()).toBe(2);

        draw(2);
        expect(sortable).toHaveBeenLastCalledWith('enable');
        expect(disabledHandles()).toBe(0);
    });
});
