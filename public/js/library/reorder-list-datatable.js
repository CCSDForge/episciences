/**
 * Reorderable lists of the volumes and of the sections: DataTable with drag-and-drop and
 * position reordering (see initReorderableDataTable() in public/js/library/reorder-datatable.js).
 *
 * Every table carrying data-reorder-url (the URL saving the new order) is initialized.
 * Requires DATATABLE_LANGUAGE and activateTooltips() (public/js/functions.js).
 */

/**
 * @param {HTMLTableElement} table
 */
function initReorderListDataTable(table) {
    const $table = $(table);

    $table.dataTable({
        fnPreDrawCallback: function () {
            const $search = $(this)
                .closest('.dataTables_wrapper')
                .find("input[type='search']");
            $search.prop('spellcheck', false);
        },
        fnDrawCallback: function () {
            activateTooltips();
        },
        lengthMenu: [
            [10, 25, 50, 100, -1],
            [10, 25, 50, 100, translate('all')],
        ],
        stateSave: true,
        ordering: false,
        pagingType: 'numbers',
        columnDefs: [
            // Exclude the position input and the drag-handle columns from search
            { searchable: false, targets: [0, 1] },
        ],
        language: DATATABLE_LANGUAGE,
    });

    initReorderableDataTable({
        $table,
        dt: $table.DataTable(),
        sortUrl: table.dataset.reorderUrl,
    });
}

$(function () {
    document
        .querySelectorAll('table[data-reorder-url]')
        .forEach(initReorderListDataTable);
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initReorderListDataTable };
}
