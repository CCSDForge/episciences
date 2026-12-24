/**
 * The criteria of a grid can only be sorted when they are all listed.
 * The first draw comes before the initialization of the sorting (partials/grid_criteria.phtml),
 * which reads the state of the handles.
 * @param {jQuery} $table
 * @param {boolean} isFiltered
 */
function updateGridSorting($table, isFiltered) {
    $table.find('span.handle').toggleClass('disabled', isFiltered);

    const $tbody = $table.find('tbody');
    if ($tbody.hasClass('ui-sortable')) {
        $tbody.sortable(isFiltered ? 'disable' : 'enable');
    }
}

$(document).ready(function () {
    createModalStructure({ hideSubmit: true });

    $('.dataTable').each(function () {
        let nbCols = $(this).find('th').length;
        let targets = [];
        for (let i = 1; i < nbCols; i++) {
            targets.push(i);
        }

        $(this).dataTable({
            stateSave: true,

            fnDrawCallback: function () {
                const settings = $(this).dataTable().fnSettings();
                updateGridSorting(
                    $(this),
                    settings.fnRecordsDisplay() !== settings.fnRecordsTotal()
                );
            },
            sDom: "<\'row-fluid\'<\'span6\'l><\'span6\'f>r>t<\'row-fluid\'<\'span6\'i><\'span6\'p>>",
            sPaginationType: 'simple_numbers',
            bAutoWidth: true,
            bSort: false,
            lengthMenu: [25, 50, 75, 100],

            oLanguage: {
                sLengthMenu:
                    translate('Afficher') + ' _MENU_ ' + translate('lignes'),
                sSearch: translate('Rechercher') + ' :',
                sZeroRecords: translate('Aucun résultat'),
                sInfo:
                    translate('Lignes') +
                    ' _START_ ' +
                    translate('à') +
                    ' _END_, ' +
                    translate('sur') +
                    ' _TOTAL_ ',
                sInfoEmpty: translate('Aucun résultat affiché'),
                sInfoFiltered: '(' + translate('filtrés sur les') + ' _MAX_)',
                oPaginate: { sPrevious: '', sNext: '' },
            },
        });
    });
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { updateGridSorting };
}
