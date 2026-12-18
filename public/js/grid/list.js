/**
 * Rating grids list (grid/list.phtml, partials/grid_criteria.phtml): DataTables, and reordering
 * of the criteria of each grid by drag and drop or by position input, saved from the reorder
 * bar (see initReorderableDataTable() in public/js/library/reorder-datatable.js).
 *
 * The tables carrying data-reorder-url (the URL saving the new order) and data-rgid (the grid)
 * can be reordered.
 */

/**
 * @param {HTMLTableElement} table
 */
function initGridDataTable(table) {
    const $table = $(table);

    $table.dataTable({
        stateSave: true,
        sDom: "<'row-fluid'<'span6'l><'span6'f>r>t<'row-fluid'<'span6'i><'span6'p>>",
        sPaginationType: 'simple_numbers',
        bAutoWidth: true,
        bSort: false,
        lengthMenu: [25, 50, 75, 100],
        language: DATATABLE_LANGUAGE,
    });

    if (table.dataset.reorderUrl) {
        initReorderableDataTable({
            $table,
            dt: $table.DataTable(),
            sortUrl: table.dataset.reorderUrl,
            params: { rgid: table.dataset.rgid },
        });
    }
}

$(document).ready(function () {
    createModalStructure({ hideSubmit: true });

    document.querySelectorAll('table.dataTable').forEach(initGridDataTable);
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initGridDataTable };
}
