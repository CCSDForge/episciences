/**
 * Rating grids list (public/js/grid/list.js): the preview of a grid opens in the shared modal
 * (app-modal.js), the page does not build it.
 */

describe('rating grids list', () => {
    beforeEach(() => {
        jest.resetModules();
        document.body.innerHTML = `
            <table class="dataTable" data-reorder-url="/grid/sort" data-rgid="3"></table>
            <table class="dataTable"></table>`;
        const dataTable = jest.fn();
        global.$ = jest.fn(target =>
            target === document
                ? { ready: callback => callback() }
                : { dataTable, DataTable: () => ({}) }
        );
        global.DATATABLE_LANGUAGE = {};
        global.initReorderableDataTable = jest.fn();
    });

    test('initializes the tables without building a modal', () => {
        expect(() => require('../../../public/js/grid/list')).not.toThrow();

        expect(global.$).toHaveBeenCalledTimes(3);
        expect(global.initReorderableDataTable).toHaveBeenCalledTimes(1);
        expect(global.initReorderableDataTable).toHaveBeenCalledWith(
            expect.objectContaining({
                sortUrl: '/grid/sort',
                params: { rgid: '3' },
            })
        );
    });
});
